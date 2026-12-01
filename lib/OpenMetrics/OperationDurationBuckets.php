<?php

declare(strict_types=1);

namespace OCA\EvaAi\OpenMetrics;

use Generator;
use OCP\IDBConnection;
use OCP\OpenMetrics\IMetricFamily;
use OCP\OpenMetrics\MetricType;

/**
 * Cumulative provider-completion and slow-tool latency bucket counts.
 *
 * Mirrors `OperationDuration` quantile gauges with aggregatable cumulative
 * buckets (`le` labels) because the Nextcloud renderer cannot emit native
 * histogram series. Counts cover the full trailing seven-day window.
 */
final class OperationDurationBuckets implements IMetricFamily {
	use DurationBucketCounts;

	private const WINDOW_SECONDS = 604800;
	/** Stored operation => exported label (same mapping as OperationDuration). */
	private const OPERATIONS = ['chat' => 'chat_completion', 'tool' => 'tool'];

	public function __construct(private IDBConnection $db) {}

	public function name(): string { return 'eva_ai_operation_duration_ms_bucket'; }
	public function type(): MetricType { return MetricType::gauge; }
	public function unit(): string { return 'samples'; }
	public function help(): string { return 'Cumulative seven-day provider chat-completion and slow-tool duration bucket counts'; }

	public function metrics(): Generator {
		$since = time() - self::WINDOW_SECONDS;
		foreach (self::OPERATIONS as $stored => $label) {
			$counts = $this->durationBucketCounts($stored, [], $since);
			if ($counts === null) continue;
			yield from $this->yieldCumulativeBuckets(['operation' => $label], $counts);
		}
	}
}
