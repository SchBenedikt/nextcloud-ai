<?php

declare(strict_types=1);

namespace OCA\EvaAi\Service;

/**
 * Deterministic synthetic corpus and latency statistics for the SQL
 * retrieval scaling baseline (issue #978).
 *
 * Everything here is pure PHP with no Nextcloud, database or network
 * dependency so the generators and percentile math are unit-testable and
 * reproducible on any host: the same (seed, size, dimension) always yields
 * byte-identical chunk content and embeddings.
 */
final class RetrievalBaseline {
    /** Vocabulary for synthetic chunk bodies; deliberately small so lexical
     *  candidate selection sees realistic token overlap between queries and
     *  documents without any real user content. */
    private const WORDS = [
        'account', 'budget', 'calendar', 'contract', 'customer', 'delivery',
        'design', 'document', 'email', 'estimate', 'finance', 'invoice',
        'meeting', 'memory', 'migration', 'note', 'order', 'payment',
        'project', 'purchase', 'quarterly', 'report', 'review', 'roadmap',
        'schedule', 'server', 'summary', 'support', 'table', 'vendor',
    ];

    /** Fixed query texts cycled by the harness; tokens overlap WORDS so the
     *  lexical prefilter and BM25 stages do real work on the corpus. */
    private const QUERIES = [
        'quarterly budget report',
        'customer contract renewal',
        'server migration schedule',
        'invoice payment summary',
        'project roadmap review',
        'vendor purchase order',
        'meeting notes calendar',
        'delivery estimate document',
    ];

    public static function queryTexts(): array {
        return self::QUERIES;
    }

    /**
     * Deterministic chunk body. $index is the zero-based global chunk index
     * inside one seeded corpus; $seed is the corpus seed.
     */
    public static function chunkText(int $index, int $seed, int $words = 96): string {
        $rng = self::rng($seed, $index);
        $parts = [];
        for ($i = 0; $i < $words; $i++) {
            $parts[] = self::WORDS[$rng() % count(self::WORDS)];
        }
        return 'bench-' . $index . ' ' . implode(' ', $parts);
    }

    /**
     * Deterministic unit-length embedding for one chunk (or a query when
     * $index is negative). Values come from PHP's MT19937, which is stable
     * across PHP versions, so corpora are bit-reproducible.
     *
     * @return list<float>
     */
    public static function embedding(int $index, int $dimension, int $seed): array {
        if ($dimension < 1 || $dimension > 16384) {
            throw new \InvalidArgumentException('Invalid benchmark embedding dimension.');
        }
        $rng = self::rng($seed, $index);
        $vector = [];
        $norm = 0.0;
        for ($i = 0; $i < $dimension; $i++) {
            // Uniform in [-1, 1); keeps every component finite and bounded.
            $value = ($rng() / mt_getrandmax()) * 2.0 - 1.0;
            $vector[] = $value;
            $norm += $value * $value;
        }
        $norm = sqrt($norm);
        if ($norm <= 0.0) {
            // Degenerate stream guard: cannot happen for dimension >= 1 in
            // practice, but a zero vector would silently disable dense scoring.
            $vector[0] = 1.0;
            return $vector;
        }
        foreach ($vector as &$value) {
            $value = (float)($value / $norm);
        }
        unset($value);
        return $vector;
    }

    /** Fixed query vector for frozen-vector retrieval measurements. */
    public static function queryEmbedding(int $dimension, int $seed): array {
        return self::embedding(-1, $dimension, $seed);
    }

    /**
     * Recipe fingerprint: identifies the exact generator inputs. Because the
     * generator is deterministic this hash plus the verified row count is the
     * corpus identity; no corpus bytes need to be stored or hashed.
     */
    public static function recipeHash(int $chunks, int $dimension, int $seed, int $documentsPerCorpus = 0): string {
        return hash('sha256', implode('|', [
            'eva-retrieval-baseline-v1', (string)$chunks, (string)$dimension,
            (string)$seed, (string)$documentsPerCorpus,
        ]));
    }

    /**
     * Nearest-rank percentile on a copy of $values; $values need not be
     * sorted. Returns null for an empty sample. p is clamped to [0, 100].
     */
    public static function percentile(array $values, float $p): ?float {
        if ($values === []) {
            return null;
        }
        $p = max(0.0, min(100.0, $p));
        $sorted = array_values(array_map('floatval', $values));
        sort($sorted, SORT_NUMERIC);
        $rank = (int)ceil(count($sorted) * $p / 100.0);
        $rank = max(1, min(count($sorted), $rank));
        return $sorted[$rank - 1];
    }

    /**
     * Aggregate per-query measurement rows into stage statistics.
     *
     * Each row is expected to carry numeric stage fields (count_ms,
     * embedding_ms, candidates_ms, hydrate_ms, scope_ms, ranking_ms,
     * total_ms), dense_sql_rows_scanned, a 'phase' of 'cold'|'warm' and a
     * 'worker' label. Returns one summary per (size, phase) pair found plus
     * throughput figures. Pure aggregation; the caller supplies the rows.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    public static function summarize(array $rows, float $wallSeconds): array {
        $stages = ['count_ms', 'embedding_ms', 'candidates_ms', 'hydrate_ms', 'scope_ms', 'ranking_ms', 'total_ms'];
        $groups = [];
        foreach ($rows as $row) {
            $size = (int)($row['chunks'] ?? 0);
            $phase = (string)($row['phase'] ?? 'warm');
            $key = $size . '|' . $phase;
            $groups[$key][] = $row;
        }
        ksort($groups, SORT_NATURAL);
        $summary = [];
        foreach ($groups as $key => $group) {
            [$size, $phase] = explode('|', $key, 2);
            $entry = [
                'chunks' => (int)$size,
                'phase' => $phase,
                'queries' => count($group),
                'rows_scanned_min' => null,
                'rows_scanned_max' => null,
                'rows_scanned_mean' => null,
                'memory_current_max_bytes' => 0,
                'stages' => [],
            ];
            $scanned = [];
            foreach ($group as $row) {
                $value = $row['dense_sql_rows_scanned'] ?? null;
                if (is_numeric($value)) {
                    $scanned[] = (float)$value;
                }
                $mem = $row['memory_current_bytes'] ?? null;
                if (is_numeric($mem)) {
                    $entry['memory_current_max_bytes'] = max($entry['memory_current_max_bytes'], (int)$mem);
                }
            }
            if ($scanned !== []) {
                $entry['rows_scanned_min'] = min($scanned);
                $entry['rows_scanned_max'] = max($scanned);
                $entry['rows_scanned_mean'] = array_sum($scanned) / count($scanned);
            }
            foreach ($stages as $stage) {
                $samples = [];
                foreach ($group as $row) {
                    $value = $row[$stage] ?? null;
                    if (is_numeric($value) && is_finite((float)$value) && $value >= 0) {
                        $samples[] = (float)$value;
                    }
                }
                if ($samples === []) {
                    continue;
                }
                $entry['stages'][$stage] = [
                    'count' => count($samples),
                    'p50_ms' => self::percentile($samples, 50.0),
                    'p95_ms' => self::percentile($samples, 95.0),
                    'p99_ms' => self::percentile($samples, 99.0),
                    'mean_ms' => array_sum($samples) / count($samples),
                ];
            }
            $summary[] = $entry;
        }
        return [
            'groups' => $summary,
            'queries_total' => count($rows),
            'wall_seconds' => $wallSeconds,
            'queries_per_second' => $wallSeconds > 0 ? count($rows) / $wallSeconds : null,
        ];
    }

    /**
     * Per-(index,seed) PRNG: a dedicated mt_srand stream per chunk keeps
     * generation O(1) per chunk with no shared state and full determinism.
     *
     * @return callable():int
     */
    private static function rng(int $seed, int $index): callable {
        // Fold index into a 32-bit seed; negative indexes (queries) are
        // offset into a disjoint range so they can never collide with chunks.
        $state = ($seed * 1000003 + $index * 7919 + 0x9E3779B9) & 0x7FFFFFFF;
        if ($state === 0) {
            $state = 1;
        }
        mt_srand($state);
        return static fn(): int => mt_rand();
    }
}
