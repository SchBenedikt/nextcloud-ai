<?php

declare(strict_types=1);

namespace OCA\EvaAi\OpenMetrics;

use Generator;
use OCP\IDBConnection;
use OCP\OpenMetrics\IMetricFamily;
use OCP\OpenMetrics\MetricType;

/**
 * Cumulative latency bucket counts for whole EVA requests.
 *
 * Nextcloud's OpenMetrics renderer emits one scalar sample per Metric and does
 * not expand native histogram `_bucket`/`_sum`/`_count` series, so this family
 * exposes Prometheus-compatible cumulative counts under an `le` label instead
 * of claiming MetricType::histogram. The `nextcloud_eva_ai_rag_request_duration_ms_bucket`
 * name ends in `_bucket`, so `histogram_quantile()` can consume the series
 * directly; counts cover the full trailing seven-day window (no sample cap).
 */
final class RagRequestDurationBuckets implements IMetricFamily {
	use DurationBucketCounts;

	private const WINDOW_SECONDS = 604800;
	private const OUTCOMES = ['complete', 'error', 'incomplete'];

	public function __construct(private IDBConnection $db) {}

	public function name(): string { return 'eva_ai_rag_request_duration_ms_bucket'; }
	public function type(): MetricType { return MetricType::gauge; }
	public function unit(): string { return 'samples'; }
	public function help(): string { return 'Cumulative seven-day EVA request duration bucket counts by outcome'; }

	public function metrics(): Generator {
		$since = time() - self::WINDOW_SECONDS;
		foreach (self::OUTCOMES as $outcome) {
			$counts = $this->durationBucketCounts('rag_request', ['model' => $outcome], $since);
			if ($counts === null) continue;
			yield from $this->yieldCumulativeBuckets(['outcome' => $outcome], $counts);
		}
	}
}
