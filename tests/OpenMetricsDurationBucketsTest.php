<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\OpenMetrics\OperationDurationBuckets;
use OCA\EvaAi\OpenMetrics\ProviderCompletionDurationBuckets;
use OCA\EvaAi\OpenMetrics\RagRequestDurationBuckets;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\OpenMetrics\IMetricFamily;
use OCP\OpenMetrics\Metric;
use PHPUnit\Framework\TestCase;

/**
 * Cumulative `le` bucket families must emit monotonic counts with bounded
 * labels and must degrade to a missing series — never fake zeros — when the
 * usage query fails.
 */
final class OpenMetricsDurationBucketsTest extends TestCase {
    protected function setUp(): void {
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            self::markTestSkipped('OCP interfaces unavailable (set NEXTCLOUD_ROOT).');
        }
    }

    /**
     * @param list<list<array<string,mixed>>|\Throwable> $results one entry per getQueryBuilder() call
     */
    private function dbWithResults(array $results): IDBConnection {
        $queue = $results;
        $db = $this->createMock(IDBConnection::class);
        $db->method('getQueryBuilder')->willReturnCallback(function () use (&$queue): IQueryBuilder {
            $next = array_shift($queue);
            if ($next === null) {
                throw new \LogicException('unexpected extra query');
            }
            $result = null;
            if ($next instanceof \Throwable) {
                $result = null;
            } else {
                $result = $this->createMock(\OCP\DB\IResult::class);
                $result->method('fetch')->willReturnOnConsecutiveCalls(...array_merge($next, [false]));
                $result->method('closeCursor')->willReturn(true);
            }

            $qb = $this->createMock(IQueryBuilder::class);
            foreach (['selectAlias', 'from', 'where', 'andWhere', 'groupBy', 'select'] as $method) {
                $qb->method($method)->willReturnSelf();
            }
            $qb->method('createNamedParameter')->willReturn('?');
            $qb->method('createFunction')->willReturnArgument(0);
            $qb->method('expr')->willReturn($this->expr());
            if ($next instanceof \Throwable) {
                $qb->method('executeQuery')->willThrowException($next);
            } else {
                $qb->method('executeQuery')->willReturn($result);
            }
            return $qb;
        });
        return $db;
    }

    private function expr(): \OCP\DB\QueryBuilder\IExpressionBuilder {
        $expr = $this->createMock(\OCP\DB\QueryBuilder\IExpressionBuilder::class);
        foreach (['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'in', 'notIn', 'isNull', 'isNotNull'] as $method) {
            $expr->method($method)->willReturn('1=1');
        }
        return $expr;
    }

    /** @return array<string,array<int,int>> le => cumulative count, keyed by label signature */
    private function collect(IMetricFamily $family): array {
        $out = [];
        foreach ($family->metrics() as $metric) {
            self::assertInstanceOf(Metric::class, $metric);
            $key = implode('|', array_map(
                static fn (string $k): string => $k . '=' . ($metric->labels[$k] ?? ''),
                array_diff(array_keys($metric->labels), ['le']),
            ));
            $out[$key][(string)$metric->labels['le']] = $metric->value;
        }
        return $out;
    }

    public function testRagRequestBucketsAreCumulativeAndIncludeOverflow(): void {
        $family = new RagRequestDurationBuckets($this->dbWithResults([
            // outcome=complete
            [
                ['le' => 100, 'samples' => 2],
                ['le' => 250, 'samples' => 3],
                ['le' => PHP_INT_MAX, 'samples' => 1],
            ],
            // outcome=error: no rows
            [],
            // outcome=incomplete
            [['le' => 5000, 'samples' => 4]],
        ]));

        $series = $this->collect($family);
        self::assertCount(3, $series);

        $complete = $series['outcome=complete'];
        self::assertSame(2, $complete['100']);
        self::assertSame(5, $complete['250']);
        self::assertSame(5, $complete['500']);
        self::assertSame(6, $complete['+Inf']);
        // Monotonic non-decreasing across all boundaries.
        $previous = 0;
        foreach ([100, 250, 500, 1000, 2500, 5000, 10000, 30000, 60000, 120000, 300000, '+Inf'] as $le) {
            self::assertGreaterThanOrEqual($previous, $complete[(string)$le]);
            $previous = $complete[(string)$le];
        }

        $error = $series['outcome=error'];
        self::assertSame(0, $error['+Inf']);

        $incomplete = $series['outcome=incomplete'];
        self::assertSame(0, $incomplete['100']);
        self::assertSame(4, $incomplete['5000']);
        self::assertSame(4, $incomplete['+Inf']);
    }

    public function testOperationBucketsMapStoredOperationsToLabels(): void {
        $family = new OperationDurationBuckets($this->dbWithResults([
            // chat -> chat_completion
            [['le' => 1000, 'samples' => 7]],
            // tool
            [['le' => 100, 'samples' => 1]],
        ]));
        $series = $this->collect($family);
        self::assertArrayHasKey('operation=chat_completion', $series);
        self::assertArrayHasKey('operation=tool', $series);
        self::assertSame(7, $series['operation=chat_completion']['1000']);
        self::assertSame(7, $series['operation=chat_completion']['+Inf']);
        self::assertSame(1, $series['operation=tool']['+Inf']);
    }

    public function testProviderBucketsUseFixedProviderTypes(): void {
        $family = new ProviderCompletionDurationBuckets($this->dbWithResults([
            [['le' => 500, 'samples' => 2]],   // ollama
            [],                               // groq
            [['le' => 100, 'samples' => 3]],   // openai_compatible
        ]));
        $series = $this->collect($family);
        self::assertCount(3, $series);
        self::assertSame(2, $series['provider=ollama']['500']);
        self::assertSame(0, $series['provider=groq']['+Inf']);
        self::assertSame(3, $series['provider=openai_compatible']['100']);
    }

    public function testFailedQueryOmitsSeriesInsteadOfFakeZeros(): void {
        $family = new RagRequestDurationBuckets($this->dbWithResults([
            new \RuntimeException('db gone'),
            [],
            [],
        ]));
        $series = $this->collect($family);
        self::assertCount(2, $series);
        self::assertArrayNotHasKey('outcome=complete', $series);
    }

    public function testBucketBoundariesAreFixedAndBounded(): void {
        $family = new RagRequestDurationBuckets($this->dbWithResults([[], [], []]));
        $series = $this->collect($family);
        foreach ($series as $labels => $buckets) {
            self::assertCount(12, $buckets, $labels);
            self::assertArrayHasKey('+Inf', $buckets);
            foreach (array_keys($buckets) as $le) {
                self::assertTrue($le === '+Inf' || in_array((int)$le, [100, 250, 500, 1000, 2500, 5000, 10000, 30000, 60000, 120000, 300000], true), (string)$le);
            }
        }
    }
}
