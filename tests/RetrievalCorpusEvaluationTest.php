<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Db\ChunkMapper;
use OCA\EvaAi\Db\Document;
use OCA\EvaAi\Db\DocumentMapper;
use OCA\EvaAi\Service\AppConfig;
use OCA\EvaAi\Service\Chunker;
use OCA\EvaAi\Service\EmbeddingProvider;
use OCA\EvaAi\Service\Searcher;
use OCA\EvaAi\Tests\Support\RetrievalCorpusFixture;
use OCA\EvaAi\Vector\VectorEmbeddingCodec;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * Issue #979: frozen multilingual retrieval corpus evaluation.
 *
 * The corpus under tests/fixtures/retrieval-corpus/ is a privacy-safe,
 * hash-frozen set of synthetic documents (German/English prose, a table, an
 * email-style thread, exact identifiers, domain phrases, a bilingual guide
 * and distractors) plus judged multilingual queries. This suite:
 *
 *   1. verifies corpus integrity (manifest SHA-256 over every file),
 *   2. verifies chunk provenance (every chunk maps back into its document),
 *   3. runs the REAL Searcher retrieval path twice per query — once as the
 *      current hybrid baseline (lexical BM25 + deterministic dense vectors +
 *      RRF + diversification) and once as the lexical-only baseline
 *      (embedding provider unavailable) — over chunk rows produced by the
 *      real Chunker,
 *   4. reports recall@5/10, MRR, nDCG@10, diversity and citation accuracy
 *      overall, per language and per category, and
 *   5. gates regressions with conservative floors.
 *
 * The dense side uses the deterministic "deterministic-bow-hash-v1" embedding
 * stand-in (see RetrievalCorpusFixture::embed): it exercises the full hybrid
 * code path — vector decode, cosine, RRF fusion — without an inference
 * server, but it is not a semantic model. Baseline numbers against real
 * embeddings are produced by the explicit live-snapshot flow in
 * docs/RETRIEVAL-BENCHMARK.md.
 */
final class RetrievalCorpusEvaluationTest extends TestCase {
    private const CHUNK_SIZE = 450;
    private const CHUNK_OVERLAP = 80;
    private const USER = 'corpus-eval-user';
    private const TOP_K = 20;

    /** Conservative regression floors (see docs/QUALITY.md). */
    private const FLOOR_RECALL_10 = 0.80;
    private const FLOOR_MRR = 0.50;
    private const FLOOR_NDCG_10 = 0.50;
    private const FLOOR_CITATION_ACCURACY = 1.0;

    private array $corpus = [];
    /** @var list<array<string,mixed>> */
    private array $rows = [];
    /** @var array<int,Document> */
    private array $documents = [];

    protected function setUp(): void {
        parent::setUp();
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            $this->markTestSkipped('Nextcloud OCP interfaces are not available');
        }
        $this->corpus = RetrievalCorpusFixture::load();
        $this->buildIndex();
    }

    private function chunker(): Chunker {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')
            ->willReturnCallback(static function (string $app, string $key, string $default): string {
                if ($key === 'chunk_size') {
                    return (string)self::CHUNK_SIZE;
                }
                if ($key === 'chunk_overlap') {
                    return (string)self::CHUNK_OVERLAP;
                }
                return $default;
            });
        return new Chunker(new AppConfig($config));
    }

    /**
     * Chunk every corpus document with the real Chunker and turn the chunks
     * into the row shape ChunkMapper::chunksForUser returns, including the
     * deterministic stand-in embedding in the stored vector format.
     */
    private function buildIndex(): void {
        $chunker = $this->chunker();
        $nextId = 1;
        foreach ($this->corpus['documents'] as $docId => $doc) {
            $document = new Document();
            $document->setId($docId);
            $document->setName($doc['title']);
            $document->setPath('Corpus/' . $doc['file']);
            $this->documents[$docId] = $document;

            $chunkIndex = 0;
            foreach ($chunker->chunk($doc['text']) as $chunk) {
                $content = (string)$chunk['content'];
                $this->rows[] = [
                    'id' => $nextId++,
                    'document_id' => $docId,
                    'chunk_index' => $chunkIndex++,
                    'content' => $content,
                    'embedding' => VectorEmbeddingCodec::encode(
                        RetrievalCorpusFixture::embed($content)
                    ),
                    'provenance' => '{}',
                ];
            }
        }
    }

    /**
     * @param 'hybrid'|'lexical' $mode
     */
    private function searcher(string $mode): Searcher {
        $chunkMapper = $this->createMock(ChunkMapper::class);
        $documentMapper = $this->createMock(DocumentMapper::class);
        $chunkMapper->method('countForUser')->willReturn(count($this->rows));
        $chunkMapper->method('chunksForUser')->willReturn($this->rows);
        $documentMapper->method('findByIds')->willReturn(array_values($this->documents));

        $provider = $this->createMock(EmbeddingProvider::class);
        if ($mode === 'hybrid') {
            $provider->method('embedQuery')->willReturnCallback(
                static fn(array $texts): array => [
                    [RetrievalCorpusFixture::embed((string)($texts[0] ?? ''))],
                    null,
                ]
            );
        } else {
            // Lexical-only baseline: the embedding provider is unavailable,
            // so the Searcher must rank on BM25 + filename/path signals alone.
            $provider->method('embedQuery')->willReturn([null, 'lexical_only_baseline']);
        }

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnArgument(2);
        return new Searcher($provider, $chunkMapper, $documentMapper, new AppConfig($config));
    }

    /**
     * Stage 1 — corpus integrity. RetrievalCorpusFixture::load() already
     * enforces the manifest hash over every file and rejects unlisted or
     * changed fixtures; here we assert the structural invariants on top.
     */
    public function testCorpusIntegrityAndManifestHash(): void {
        $corpus = $this->corpus;
        self::assertSame(RetrievalCorpusFixture::VERSION, $corpus['manifest']['version'] ?? null);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $corpus['corpus_sha256']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $corpus['queries_sha256']);

        // Every document file exists, is listed in files{}, and is non-empty.
        $files = $corpus['manifest']['files'] ?? [];
        foreach ($corpus['documents'] as $docId => $doc) {
            self::assertArrayHasKey($doc['file'], $files, "doc {$docId} file missing from manifest");
            self::assertNotSame('', trim($doc['text']), "doc {$docId} is empty");
        }

        // Query coverage: both languages and the required real-world
        // categories are represented.
        $languages = [];
        $categories = [];
        foreach ($corpus['queries'] as $q) {
            $languages[$q['language']] = true;
            $categories[$q['category']] = true;
            self::assertNotEmpty($q['relevance'], "query {$q['id']} has no judged relevance");
        }
        self::assertArrayHasKey('de', $languages);
        self::assertArrayHasKey('en', $languages);
        foreach (['semantic', 'exact_identifier', 'phrase', 'table', 'email', 'multilingual'] as $required) {
            self::assertArrayHasKey($required, $categories, "category '{$required}' missing from queries.json");
        }
    }

    /**
     * Stage 2 — chunk provenance. Every chunk produced by the real Chunker
     * must map back verbatim into its source document (citation validity at
     * index time), and chunk order must follow document order.
     */
    public function testChunkProvenance(): void {
        self::assertNotEmpty($this->rows, 'corpus produced no chunks');
        $flatSources = [];
        foreach ($this->corpus['documents'] as $docId => $doc) {
            $flatSources[$docId] = RetrievalCorpusFixture::normalise($doc['text']);
        }

        $lastDoc = 0;
        $lastIndex = -1;
        foreach ($this->rows as $row) {
            $docId = (int)$row['document_id'];
            self::assertGreaterThanOrEqual($lastDoc, $docId, 'chunks are not grouped by document');
            if ($docId !== $lastDoc) {
                $lastIndex = -1;
            }
            self::assertGreaterThan($lastIndex, (int)$row['chunk_index'], 'chunk_index not increasing within document');
            $lastDoc = $docId;
            $lastIndex = (int)$row['chunk_index'];

            $content = (string)$row['content'];
            $source = $flatSources[$docId];
            // The chunker may prepend a section heading, so verify the body
            // (content minus leading heading lines) occurs verbatim.
            $body = (string)preg_replace('/^(#{1,6}\s[^\n]*\n?)+/u', '', $content);
            self::assertNotSame('', trim($body), 'empty chunk body');
            self::assertNotFalse(
                mb_strpos($source, RetrievalCorpusFixture::normalise($body)),
                "chunk {$row['id']} content does not exist verbatim in document {$docId}"
            );
        }
    }

    /**
     * Stage 3 — run both retrieval baselines over every judged query and
     * compute document-level metrics. Returns per-backend report rows.
     *
     * @return array<string,array{overall:array<string,float>,by_language:array<string,array<string,float>>,by_category:array<string,array<string,float>>,details:list<string>,citation:float,diversity:float,isolation_violations:int}>
     */
    private function runEvaluation(): array {
        $reports = [];
        foreach (['hybrid', 'lexical'] as $mode) {
            $searcher = $this->searcher($mode);
            $overallRows = [];
            $byLanguage = [];
            $byCategory = [];
            $details = [];
            $citationSum = 0.0;
            $diversitySum = 0.0;
            $isolationViolations = 0;

            foreach ($this->corpus['queries'] as $query) {
                $results = $searcher->search(self::USER, $query['text'], self::TOP_K);

                foreach ($results as $result) {
                    $docId = (int)$result['documentId'];
                    if (!isset($this->documents[$docId])) {
                        $isolationViolations++;
                    }
                }

                $rankedDocs = RetrievalCorpusFixture::uniqueDocumentOrder($results);
                $metrics = RetrievalCorpusFixture::queryMetrics($rankedDocs, $query['relevance']);
                $diversity = RetrievalCorpusFixture::diversity($results, 10);
                $citation = RetrievalCorpusFixture::citationAccuracy($results, $this->corpus['documents']);

                $row = $metrics + [
                    'distinct_documents@10' => (float)$diversity['distinct_documents'],
                    'duplicate_chunk_rate@10' => $diversity['duplicate_chunk_rate'],
                    'citation_accuracy' => $citation,
                ];
                $overallRows[] = $metrics;
                $byLanguage[$query['language']][] = $metrics;
                $byCategory[$query['category']][] = $metrics;
                $citationSum += $citation;
                $diversitySum += (float)$diversity['distinct_documents'];

                $details[] = sprintf(
                    '  %-26s cat=%-17s lang=%s recall@5=%.2f recall@10=%.2f mrr=%.2f ndcg@10=%.2f docs@10=%d cite=%.2f',
                    $query['id'],
                    $query['category'],
                    $query['language'],
                    $metrics['recall@5'],
                    $metrics['recall@10'],
                    $metrics['mrr'],
                    $metrics['ndcg@10'],
                    $diversity['distinct_documents'],
                    $citation
                );
            }

            $n = max(1, count($this->corpus['queries']));
            $reports[$mode] = [
                'overall' => RetrievalCorpusFixture::aggregate($overallRows),
                'by_language' => array_map(
                    static fn(array $rows): array => RetrievalCorpusFixture::aggregate($rows),
                    $byLanguage
                ),
                'by_category' => array_map(
                    static fn(array $rows): array => RetrievalCorpusFixture::aggregate($rows),
                    $byCategory
                ),
                'details' => $details,
                'citation' => $citationSum / $n,
                'diversity' => $diversitySum / $n,
                'isolation_violations' => $isolationViolations,
            ];
        }
        return $reports;
    }

    /**
     * Stage 4 — metric report + regression gates. Prints a per-query and
     * per-category breakdown for both baselines, then asserts floors.
     */
    public function testHybridAndLexicalBaselines(): void {
        $reports = $this->runEvaluation();

        $lines = ["\n[Retrieval corpus evaluation - Issue #979]",
            'corpus_sha256=' . substr($this->corpus['corpus_sha256'], 0, 16)
            . ' queries_sha256=' . substr($this->corpus['queries_sha256'], 0, 16),
            'documents=' . count($this->corpus['documents']) . ' chunks=' . count($this->rows)
            . ' queries=' . count($this->corpus['queries'])];
        foreach (['hybrid', 'lexical'] as $mode) {
            $report = $reports[$mode];
            $lines[] = sprintf(
                "[%s] recall@5=%.3f recall@10=%.3f mrr=%.3f ndcg@10=%.3f citation=%.3f distinctDocs@10=%.2f isolationViolations=%d",
                $mode,
                $report['overall']['recall@5'],
                $report['overall']['recall@10'],
                $report['overall']['mrr'],
                $report['overall']['ndcg@10'],
                $report['citation'],
                $report['diversity'],
                $report['isolation_violations']
            );
            foreach ($report['by_language'] as $lang => $metrics) {
                $lines[] = sprintf(
                    '  lang=%-5s recall@10=%.3f mrr=%.3f ndcg@10=%.3f',
                    $lang, $metrics['recall@10'], $metrics['mrr'], $metrics['ndcg@10']
                );
            }
            foreach ($report['by_category'] as $cat => $metrics) {
                $lines[] = sprintf(
                    '  cat=%-17s recall@10=%.3f mrr=%.3f ndcg@10=%.3f',
                    $cat, $metrics['recall@10'], $metrics['mrr'], $metrics['ndcg@10']
                );
            }
            $lines = array_merge($lines, $report['details']);
        }
        fwrite(STDERR, implode("\n", $lines) . "\n");

        foreach (['hybrid', 'lexical'] as $mode) {
            $report = $reports[$mode];
            self::assertSame(0, $report['isolation_violations'], "{$mode}: results outside the corpus");
            self::assertGreaterThanOrEqual(
                self::FLOOR_CITATION_ACCURACY,
                $report['citation'],
                "{$mode}: citation accuracy below floor"
            );
            self::assertGreaterThanOrEqual(
                self::FLOOR_RECALL_10,
                $report['overall']['recall@10'],
                "{$mode}: recall@10 below regression floor"
            );
            self::assertGreaterThanOrEqual(
                self::FLOOR_MRR,
                $report['overall']['mrr'],
                "{$mode}: MRR below regression floor"
            );
            self::assertGreaterThanOrEqual(
                self::FLOOR_NDCG_10,
                $report['overall']['ndcg@10'],
                "{$mode}: nDCG@10 below regression floor"
            );
        }

        // The hybrid baseline must not be meaningfully worse than the
        // lexical-only baseline on this corpus.
        self::assertGreaterThanOrEqual(
            $reports['lexical']['overall']['recall@10'] - 0.10,
            $reports['hybrid']['overall']['recall@10'],
            'hybrid retrieval regressed below the lexical-only baseline'
        );
        self::assertGreaterThanOrEqual(
            $reports['lexical']['overall']['mrr'] - 0.10,
            $reports['hybrid']['overall']['mrr'],
            'hybrid MRR regressed below the lexical-only baseline'
        );
    }
}
