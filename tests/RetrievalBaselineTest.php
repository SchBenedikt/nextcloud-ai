<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Service\RetrievalBaseline;
use PHPUnit\Framework\TestCase;

/**
 * Covers the deterministic corpus generator and percentile aggregation used
 * by tests/runtime/retrieval-baseline.php (issue #978). The generator must
 * be bit-reproducible so baseline reports can be compared across hosts and
 * runs; the statistics must match the nearest-rank convention already used
 * by RetrievalBenchmark.
 */
final class RetrievalBaselineTest extends TestCase {
    public function testChunkTextIsDeterministic(): void {
        $a = RetrievalBaseline::chunkText(42, 978);
        $b = RetrievalBaseline::chunkText(42, 978);
        $this->assertSame($a, $b);
        $this->assertStringStartsWith('bench-42 ', $a);
        $this->assertNotSame($a, RetrievalBaseline::chunkText(42, 979));
        $this->assertNotSame($a, RetrievalBaseline::chunkText(43, 978));
    }

    public function testEmbeddingIsDeterministicUnitVector(): void {
        $a = RetrievalBaseline::embedding(7, 64, 978);
        $b = RetrievalBaseline::embedding(7, 64, 978);
        $this->assertSame($a, $b);
        $this->assertCount(64, $a);
        $norm = 0.0;
        foreach ($a as $value) {
            $this->assertIsFloat($value);
            $this->assertGreaterThan(-1.0, $value);
            $this->assertLessThanOrEqual(1.0, $value);
            $norm += $value * $value;
        }
        $this->assertEqualsWithDelta(1.0, sqrt($norm), 1e-9);
        $this->assertNotSame($a, RetrievalBaseline::embedding(7, 64, 979));
        $this->assertNotSame($a, RetrievalBaseline::embedding(8, 64, 978));
        $this->assertCount(32, RetrievalBaseline::embedding(7, 32, 978));
    }

    public function testQueryEmbeddingDiffersFromChunks(): void {
        $query = RetrievalBaseline::queryEmbedding(16, 978);
        $chunk = RetrievalBaseline::embedding(0, 16, 978);
        $this->assertNotSame($query, $chunk);
    }

    public function testRecipeHashCapturesInputs(): void {
        $base = RetrievalBaseline::recipeHash(1000, 128, 978);
        $this->assertSame($base, RetrievalBaseline::recipeHash(1000, 128, 978));
        $this->assertNotSame($base, RetrievalBaseline::recipeHash(10000, 128, 978));
        $this->assertNotSame($base, RetrievalBaseline::recipeHash(1000, 256, 978));
        $this->assertNotSame($base, RetrievalBaseline::recipeHash(1000, 128, 979));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $base);
    }

    public function testPercentileNearestRank(): void {
        $this->assertNull(RetrievalBaseline::percentile([], 50.0));
        $values = [10.0, 20.0, 30.0, 40.0];
        // ceil(4 * p / 100): p50 -> index 2 (20), p95 -> index 4 (40).
        $this->assertSame(20.0, RetrievalBaseline::percentile($values, 50.0));
        $this->assertSame(40.0, RetrievalBaseline::percentile($values, 95.0));
        $this->assertSame(10.0, RetrievalBaseline::percentile($values, 0.0));
        $this->assertSame(40.0, RetrievalBaseline::percentile($values, 100.0));
        // Unsorted input and single sample.
        $this->assertSame(20.0, RetrievalBaseline::percentile([40.0, 10.0, 30.0, 20.0], 50.0));
        $this->assertSame(7.5, RetrievalBaseline::percentile([7.5], 99.0));
    }

    public function testSummarizeAggregatesStagesAndRowsScanned(): void {
        $rows = [];
        foreach ([100.0, 200.0, 300.0] as $i => $total) {
            $rows[] = [
                'chunks' => 1000,
                'phase' => $i === 0 ? 'cold' : 'warm',
                'total_ms' => $total,
                'candidates_ms' => $total / 2,
                'dense_sql_rows_scanned' => 1000,
                'memory_current_bytes' => 1024 * ($i + 1),
            ];
        }
        $summary = RetrievalBaseline::summarize($rows, 2.0);
        $this->assertSame(3, $summary['queries_total']);
        $this->assertEqualsWithDelta(1.5, $summary['queries_per_second'], 1e-9);
        $this->assertCount(2, $summary['groups']);
        $warm = $summary['groups'][1];
        $this->assertSame(1000, $warm['chunks']);
        $this->assertSame('warm', $warm['phase']);
        $this->assertSame(2, $warm['queries']);
        $this->assertSame(1000.0, $warm['rows_scanned_min']);
        $this->assertSame(3072, $warm['memory_current_max_bytes']);
        // Nearest-rank: p50 of [200, 300] is the first order statistic.
        $this->assertSame(200.0, $warm['stages']['total_ms']['p50_ms']);
        $this->assertSame(300.0, $warm['stages']['total_ms']['p99_ms']);
        $cold = $summary['groups'][0];
        $this->assertSame('cold', $cold['phase']);
        $this->assertSame(1, $cold['queries']);
    }

    public function testSummarizeHandlesMissingStages(): void {
        $summary = RetrievalBaseline::summarize(
            [['chunks' => 10, 'phase' => 'warm', 'total_ms' => 'not-a-number']],
            0.0
        );
        $this->assertNull($summary['queries_per_second']);
        $this->assertSame([], $summary['groups'][0]['stages']);
    }
}
