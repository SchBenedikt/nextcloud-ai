<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests\Support;

/**
 * Loader and metric helpers for the frozen multilingual retrieval corpus
 * (tests/fixtures/retrieval-corpus, Issue #979).
 *
 * The class is deliberately free of PHPUnit and Nextcloud dependencies so
 * the same code path can be used by the PHPUnit evaluation test and by the
 * standalone runtime script tests/runtime/retrieval-corpus-eval.php.
 *
 * All content is synthetic: document names, identifiers, addresses and
 * people are fictitious.
 */
final class RetrievalCorpusFixture {
    public const VERSION = 1;
    public const EMBEDDING_DIMS = 128;

    private const MANIFEST = 'manifest.json';
    private const QUERIES = 'queries.json';

    private function __construct() {
    }

    public static function dir(): string {
        return dirname(__DIR__) . '/fixtures/retrieval-corpus';
    }

    /**
     * SHA-256 over the sorted "relative-path<TAB>file-sha256" lines of every
     * corpus file except manifest.json itself.
     *
     * @param array<string,string> $files path => sha256
     */
    public static function corpusHash(array $files): string {
        ksort($files, SORT_STRING);
        $lines = [];
        foreach ($files as $path => $hash) {
            $lines[] = $path . "\t" . $hash;
        }
        return hash('sha256', implode("\n", $lines) . "\n");
    }

    /**
     * Scan the corpus directory and return relative path => sha256 for every
     * regular file except manifest.json. Paths use forward slashes.
     *
     * @return array<string,string>
     */
    public static function scanFiles(string $dir = ''): array {
        $dir = $dir === '' ? self::dir() : $dir;
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            if ($rel === self::MANIFEST) {
                continue;
            }
            $hash = hash_file('sha256', $file->getPathname());
            if (!is_string($hash)) {
                throw new \RuntimeException('Cannot hash corpus file: ' . $rel);
            }
            $files[$rel] = $hash;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /**
     * Regenerate the files/corpus_sha256/queries_sha256 fields of
     * manifest.json in place, preserving all other fields.
     */
    public static function writeManifest(): array {
        $dir = self::dir();
        $manifestFile = $dir . '/' . self::MANIFEST;
        $manifest = self::readJson($manifestFile);
        if (($manifest['version'] ?? null) !== self::VERSION) {
            throw new \RuntimeException('Unsupported corpus manifest version.');
        }
        $files = self::scanFiles($dir);
        $manifest['files'] = $files;
        $manifest['corpus_sha256'] = self::corpusHash($files);
        $manifest['queries_sha256'] = hash_file('sha256', $dir . '/' . self::QUERIES);
        if (!is_string($manifest['queries_sha256'])) {
            throw new \RuntimeException('Cannot hash queries.json.');
        }
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new \RuntimeException('Cannot encode manifest.json.');
        }
        if (file_put_contents($manifestFile, $json . "\n") === false) {
            throw new \RuntimeException('Cannot write manifest.json.');
        }
        return $manifest;
    }

    /**
     * Load and fully validate the frozen corpus.
     *
     * @return array{
     *   manifest: array<string,mixed>,
     *   corpus_sha256: string,
     *   queries_sha256: string,
     *   documents: array<int,array{file:string,title:string,language:string,kind:string,text:string}>,
     *   queries: list<array{id:string,language:string,category:string,text:string,relevance:array<int,int>}>
     * }
     */
    public static function load(): array {
        $dir = self::dir();
        $manifestFile = $dir . '/' . self::MANIFEST;
        $manifest = self::readJson($manifestFile);
        if (($manifest['version'] ?? null) !== self::VERSION) {
            throw new \RuntimeException('Unsupported corpus manifest version.');
        }

        // Integrity gate: every listed file must exist with the recorded hash,
        // and no unlisted corpus file may exist.
        $expected = $manifest['files'] ?? null;
        if (!is_array($expected) || $expected === []) {
            throw new \RuntimeException('Manifest lists no corpus files.');
        }
        $actual = self::scanFiles($dir);
        ksort($expected, SORT_STRING);
        foreach ($expected as $path => $hash) {
            if (!is_string($path) || !is_string($hash)) {
                throw new \RuntimeException('Malformed manifest file entry.');
            }
            if (($actual[$path] ?? null) !== $hash) {
                throw new \RuntimeException(
                    "Corpus file changed without manifest update: {$path}. "
                    . 'Regenerate with: php tests/runtime/retrieval-corpus-eval.php --write-manifest'
                );
            }
            unset($actual[$path]);
        }
        if ($actual !== []) {
            throw new \RuntimeException(
                'Unlisted corpus file(s) present: ' . implode(', ', array_keys($actual))
                . '. Regenerate the manifest after adding fixtures.'
            );
        }
        $corpusHash = self::corpusHash($expected);
        if (!is_string($manifest['corpus_sha256'] ?? null)
            || !hash_equals($manifest['corpus_sha256'], $corpusHash)) {
            throw new \RuntimeException('Corpus hash does not match the frozen manifest.');
        }

        // Documents.
        $docEntries = $manifest['documents'] ?? null;
        if (!is_array($docEntries) || $docEntries === []) {
            throw new \RuntimeException('Manifest lists no documents.');
        }
        $documents = [];
        foreach ($docEntries as $id => $meta) {
            $id = (int)$id;
            if ($id < 1 || !is_array($meta)) {
                throw new \RuntimeException('Malformed document entry.');
            }
            $file = $meta['file'] ?? null;
            if (!is_string($file) || !isset($expected[$file])) {
                throw new \RuntimeException("Document {$id} references an unlisted file.");
            }
            $path = $dir . '/' . $file;
            $text = @file_get_contents($path);
            if (!is_string($text) || trim($text) === '') {
                throw new \RuntimeException("Cannot read corpus document {$file}.");
            }
            $documents[$id] = [
                'file' => $file,
                'title' => (string)($meta['title'] ?? $file),
                'language' => (string)($meta['language'] ?? 'unknown'),
                'kind' => (string)($meta['kind'] ?? 'unknown'),
                'text' => $text,
            ];
        }

        // Queries.
        $queriesFile = $dir . '/' . self::QUERIES;
        $queriesRaw = self::readJson($queriesFile);
        $queriesList = $queriesRaw['queries'] ?? null;
        if (!is_array($queriesList) || $queriesList === []) {
            throw new \RuntimeException('queries.json lists no queries.');
        }
        $queries = [];
        $seen = [];
        foreach ($queriesList as $q) {
            if (!is_array($q)) {
                throw new \RuntimeException('Malformed query entry.');
            }
            $id = $q['id'] ?? null;
            $text = $q['text'] ?? null;
            $language = $q['language'] ?? null;
            $category = $q['category'] ?? null;
            $relevance = $q['relevance'] ?? null;
            if (!is_string($id) || $id === '' || isset($seen[$id])
                || !is_string($text) || trim($text) === ''
                || !in_array($language, ['de', 'en', 'mixed'], true)
                || !is_string($category) || $category === ''
                || !is_array($relevance) || $relevance === []) {
                throw new \RuntimeException("Malformed or duplicate query entry: " . (string)$id);
            }
            $grades = [];
            foreach ($relevance as $docId => $grade) {
                $docId = (int)$docId;
                if (!isset($documents[$docId]) || !is_int($grade) || $grade < 1 || $grade > 3) {
                    throw new \RuntimeException(
                        "Query {$id} has relevance for unknown document or bad grade."
                    );
                }
                $grades[$docId] = $grade;
            }
            $seen[$id] = true;
            $queries[] = [
                'id' => $id,
                'language' => $language,
                'category' => $category,
                'text' => $text,
                'relevance' => $grades,
            ];
        }

        $queriesHash = hash_file('sha256', $queriesFile);
        if (!is_string($queriesHash)) {
            throw new \RuntimeException('Cannot hash queries.json.');
        }

        return [
            'manifest' => $manifest,
            'corpus_sha256' => $corpusHash,
            'queries_sha256' => $queriesHash,
            'documents' => $documents,
            'queries' => $queries,
        ];
    }

    /**
     * Deterministic bag-of-words hashing embedder used as the frozen
     * embedding space for offline evaluation ("deterministic-bow-hash-v1").
     * The same function embeds documents (chunk rows) and queries, so the
     * dense component of the hybrid Searcher is exercised end-to-end without
     * an inference server. It is a stand-in, not a semantic model: it cannot
     * match synonyms, paraphrases or cross-lingual equivalents.
     *
     * @return list<float> L2-normalized vector of EMBEDDING_DIMS dimensions
     */
    public static function embed(string $text, int $dims = self::EMBEDDING_DIMS): array {
        $tokens = self::wordTokens($text);
        $vector = array_fill(0, $dims, 0.0);
        foreach ($tokens as $token) {
            // Two independent hashes reduce single-collision dominance.
            $h1 = crc32($token);
            $h2 = (int)hexdec(substr(hash('fnv1a64', $token), 0, 8));
            $vector[$h1 % $dims] += 1.0;
            $vector[($h2 + $h1) % $dims] += 0.5;
        }
        $norm = 0.0;
        foreach ($vector as $v) {
            $norm += $v * $v;
        }
        $norm = sqrt($norm);
        if ($norm <= 0.0) {
            // Deterministic nonzero fallback so the vector stays valid.
            $vector[0] = 1.0;
            return $vector;
        }
        foreach ($vector as $i => $v) {
            $vector[$i] = $v / $norm;
        }
        return $vector;
    }

    /** @return list<string> */
    private static function wordTokens(string $text): array {
        preg_match_all('/\p{L}\p{M}*+[\p{L}\p{M}\p{N}_]*+|\p{N}+/u', mb_strtolower($text), $matches);
        return array_map('strval', $matches[0] ?? []);
    }

    /**
     * Document-level metrics for one query against an already-ranked list of
     * unique document IDs (best first).
     *
     * @param list<int> $rankedDocIds unique document ids in rank order
     * @param array<int,int> $relevance document id => grade 1..3
     * @return array{recall@5:float,recall@10:float,mrr:float,ndcg@10:float}
     */
    public static function queryMetrics(array $rankedDocIds, array $relevance): array {
        $relevantDocs = array_filter($relevance, static fn(int $g): bool => $g > 0);
        $total = max(1, count($relevantDocs));

        $recall5 = 0.0;
        $recall10 = 0.0;
        foreach ([5, 10] as $k) {
            $hits = 0;
            foreach (array_slice($rankedDocIds, 0, $k) as $docId) {
                if (isset($relevantDocs[$docId])) {
                    $hits++;
                }
            }
            $value = $hits / $total;
            if ($k === 5) {
                $recall5 = $value;
            } else {
                $recall10 = $value;
            }
        }

        $mrr = 0.0;
        foreach ($rankedDocIds as $pos => $docId) {
            if (isset($relevantDocs[$docId])) {
                $mrr = 1.0 / ($pos + 1);
                break;
            }
        }

        $dcg = 0.0;
        foreach (array_slice($rankedDocIds, 0, 10) as $pos => $docId) {
            $grade = $relevance[$docId] ?? 0;
            $dcg += (2 ** $grade - 1) / log($pos + 2, 2);
        }
        $idealGrades = array_values($relevance);
        rsort($idealGrades);
        $idcg = 0.0;
        foreach (array_slice($idealGrades, 0, 10) as $pos => $grade) {
            $idcg += (2 ** $grade - 1) / log($pos + 2, 2);
        }
        $ndcg = $idcg > 0.0 ? $dcg / $idcg : 0.0;

        return [
            'recall@5' => $recall5,
            'recall@10' => $recall10,
            'mrr' => $mrr,
            'ndcg@10' => $ndcg,
        ];
    }

    /**
     * Macro-average per-metric values over a list of per-query metric rows.
     *
     * @param list<array<string,float>> $rows
     * @return array<string,float>
     */
    public static function aggregate(array $rows): array {
        $keys = ['recall@5', 'recall@10', 'mrr', 'ndcg@10'];
        $out = array_fill_keys($keys, 0.0);
        if ($rows === []) {
            return $out;
        }
        foreach ($rows as $row) {
            foreach ($keys as $key) {
                $out[$key] += (float)($row[$key] ?? 0.0);
            }
        }
        foreach ($keys as $key) {
            $out[$key] /= count($rows);
        }
        return $out;
    }

    /**
     * Collapse a ranked search-result list (each entry has documentId) into
     * the ordered list of unique document ids.
     *
     * @param list<array<string,mixed>> $results
     * @return list<int>
     */
    public static function uniqueDocumentOrder(array $results): array {
        $seen = [];
        $order = [];
        foreach ($results as $result) {
            $docId = (int)($result['documentId'] ?? 0);
            if ($docId > 0 && !isset($seen[$docId])) {
                $seen[$docId] = true;
                $order[] = $docId;
            }
        }
        return $order;
    }

    /**
     * Diversity measures over the first $k result rows: distinct documents and
     * duplicate chunk rate.
     *
     * @param list<array<string,mixed>> $results
     * @return array{distinct_documents:int,duplicate_chunk_rate:float}
     */
    public static function diversity(array $results, int $k = 10): array {
        $top = array_slice($results, 0, $k);
        $docs = [];
        $chunkIds = [];
        foreach ($top as $result) {
            $docs[(int)($result['documentId'] ?? 0)] = true;
            $chunkIds[] = (int)($result['chunkId'] ?? 0);
        }
        $returned = count($top);
        $uniqueChunks = count(array_unique($chunkIds));
        return [
            'distinct_documents' => count($docs),
            'duplicate_chunk_rate' => $returned === 0 ? 0.0 : ($returned - $uniqueChunks) / $returned,
        ];
    }

    /**
     * Citation accuracy: fraction of result rows whose chunk content occurs
     * verbatim (after whitespace/case normalisation) inside the document it is
     * attributed to, and whose document id exists in the corpus.
     *
     * @param list<array<string,mixed>> $results
     * @param array<int,array{text:string}> $documents
     */
    public static function citationAccuracy(array $results, array $documents): float {
        if ($results === []) {
            return 1.0;
        }
        $valid = 0;
        foreach ($results as $result) {
            $docId = (int)($result['documentId'] ?? 0);
            $content = (string)($result['content'] ?? '');
            if (!isset($documents[$docId]) || $content === '') {
                continue;
            }
            $source = self::normalise($documents[$docId]['text']);
            // The Chunker may prepend the section heading to a chunk whose
            // body starts later in the document, so check the body without
            // leading heading lines as well as the full content.
            $body = (string)preg_replace('/^(#{1,6}\s[^\n]*\n?)+/u', '', $content);
            if (mb_strpos($source, self::normalise($content)) !== false
                || ($body !== '' && mb_strpos($source, self::normalise($body)) !== false)) {
                $valid++;
            }
        }
        return $valid / count($results);
    }

    public static function normalise(string $text): string {
        return trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }

    /** @return array<string,mixed> */
    private static function readJson(string $file): array {
        if (!is_file($file) || filesize($file) > 8388608) {
            throw new \RuntimeException('Missing or oversized corpus JSON file: ' . basename($file));
        }
        $data = json_decode((string)file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException('Expected JSON object in ' . basename($file));
        }
        return $data;
    }
}
