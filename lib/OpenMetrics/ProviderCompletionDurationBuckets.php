<?php

declare(strict_types=1);

namespace OCA\EvaAi\OpenMetrics;

use Generator;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\OpenMetrics\IMetricFamily;
use OCP\OpenMetrics\MetricType;

/**
 * Cumulative provider completion latency bucket counts by fixed provider type.
 *
 * Mirrors `ProviderCompletionDuration` quantile gauges with aggregatable
 * cumulative buckets (`le` labels) because the Nextcloud renderer cannot emit
 * native histogram series. Counts cover the full trailing seven-day window.
 * Provider/profile IDs are never exported — only the three fixed types.
 */
final class ProviderCompletionDurationBuckets implements IMetricFamily {
	use DurationBucketCounts;

	private const WINDOW_SECONDS = 604800;

	public function __construct(private IDBConnection $db) {}

	public function name(): string { return 'eva_ai_provider_completion_duration_ms_bucket'; }
	public function type(): MetricType { return MetricType::gauge; }
	public function unit(): string { return 'samples'; }
	public function help(): string { return 'Cumulative seven-day provider completion duration bucket counts by provider type'; }

	public function metrics(): Generator {
		$since = time() - self::WINDOW_SECONDS;
		$providers = [
			'ollama' => ['ollama'],
			'groq' => ['groq'],
			'openai_compatible' => null,
		];

		foreach ($providers as $providerType => $providerIds) {
			$extraWhere = static function ($q, $expr) use ($providerIds): void {
				if ($providerIds !== null) {
					$q->andWhere($expr->in('provider', $q->createNamedParameter($providerIds, IQueryBuilder::PARAM_STR_ARRAY)));
				} else {
					$q->andWhere($expr->neq('provider', $q->createNamedParameter('ollama')))
						->andWhere($expr->neq('provider', $q->createNamedParameter('groq')));
				}
			};
			$counts = $this->durationBucketCounts('chat', [], $since, $extraWhere);
			if ($counts === null) continue;
			yield from $this->yieldCumulativeBuckets(['provider' => $providerType], $counts);
		}
	}
}
