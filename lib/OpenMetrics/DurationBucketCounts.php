<?php

declare(strict_types=1);

namespace OCA\EvaAi\OpenMetrics;

use Generator;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Shared bounded-window bucket aggregation over `eva_ai_usage.duration_ms`.
 *
 * Counts are computed in SQL with a fixed CASE bucket map so a scrape reads an
 * aggregate instead of raw samples. The trailing window matches the quantile
 * gauge families; there is no row cap because bucket counts must cover the
 * full window to stay aggregatable across the fleet.
 */
trait DurationBucketCounts {
	/** Fixed upper bounds in milliseconds; the last implicit bound is +Inf. */
	private const DURATION_BUCKETS = [100, 250, 500, 1000, 2500, 5000, 10000, 30000, 60000, 120000, 300000];
	private const DURATION_BUCKET_OVERFLOW = PHP_INT_MAX;

	/**
	 * @param string $operation fixed operation column value
	 * @param array<string,string> $dimension fixed column equality filters
	 * @param int $since unix timestamp lower bound (inclusive)
	 * @param callable|null $extraWhere receives (IQueryBuilder, IExpressionBuilder) and must add conditions
	 * @return array{0:array<int,int>,1:int}|null non-cumulative buckets plus overflow, null on failure
	 */
	private function durationBucketCounts(string $operation, array $dimension, int $since, ?callable $extraWhere = null): ?array {
		$q = $this->db->getQueryBuilder();
		$bucketCase = 'CASE';
		foreach (self::DURATION_BUCKETS as $bound) {
			$bucketCase .= ' WHEN duration_ms <= ' . $q->createNamedParameter($bound, IQueryBuilder::PARAM_INT)
				. ' THEN ' . $q->createNamedParameter($bound, IQueryBuilder::PARAM_INT);
		}
		$bucketCase .= ' ELSE ' . $q->createNamedParameter(self::DURATION_BUCKET_OVERFLOW, IQueryBuilder::PARAM_INT) . ' END';

		$q->selectAlias($q->createFunction($bucketCase), 'le')
			->selectAlias($q->createFunction('COUNT(*)'), 'samples')
			->from('eva_ai_usage')
			->where($q->expr()->eq('operation', $q->createNamedParameter($operation)))
			->andWhere($q->expr()->gte('created_at', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->gt('duration_ms', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		foreach ($dimension as $column => $value) {
			$q->andWhere($q->expr()->eq($column, $q->createNamedParameter($value)));
		}
		if ($extraWhere !== null) {
			$extraWhere($q, $q->expr());
		}
		$q->groupBy($q->createFunction($bucketCase));

		try {
			$result = $q->executeQuery();
			$buckets = [];
			$overflow = 0;
			try {
				while (($row = $result->fetch()) !== false) {
					$le = (int)$row['le'];
					$samples = max(0, (int)$row['samples']);
					if ($le === self::DURATION_BUCKET_OVERFLOW) {
						$overflow += $samples;
					} else {
						$buckets[$le] = ($buckets[$le] ?? 0) + $samples;
					}
				}
			} finally {
				$result->closeCursor();
			}
			return [$buckets, $overflow];
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Yield cumulative `le` bucket metrics for one series.
	 *
	 * @param array<string,string> $labels fixed non-`le` labels
	 * @param array{0:array<int,int>,1:int} $counts from durationBucketCounts()
	 */
	private function yieldCumulativeBuckets(array $labels, array $counts): Generator {
		[$buckets, $overflow] = $counts;
		$cumulative = 0;
		foreach (self::DURATION_BUCKETS as $bound) {
			$cumulative += $buckets[$bound] ?? 0;
			yield new \OCP\OpenMetrics\Metric($cumulative, $labels + ['le' => (string)$bound]);
		}
		yield new \OCP\OpenMetrics\Metric($cumulative + $overflow, $labels + ['le' => '+Inf']);
	}
}
