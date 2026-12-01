<?php

declare(strict_types=1);

namespace OCA\EvaAi\Service;

/** Parses ISO date-time values without changing the meaning of explicit offsets. */
final class CalendarTimeParser {
	public static function parseIsoDateTime(string $value, \DateTimeZone $userTimeZone): ?\DateTimeImmutable {
		$value = trim($value);
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?(Z|[+-]\d{2}:?\d{2})?$/', $value, $m)) {
			return null;
		}

		// PHP's DateTimeImmutable silently normalizes impossible calendar
		// dates (e.g. 2026-02-30 becomes 2026-03-02). Validate every component
		// explicitly so invalid input is rejected instead of shifted.
		$year = (int)$m[1];
		$month = (int)$m[2];
		$day = (int)$m[3];
		$hour = (int)$m[4];
		$minute = (int)$m[5];
		$second = (int)($m[6] ?? 0);
		$offset = $m[7] ?? '';
		if (!checkdate($month, $day, $year)) {
			return null;
		}
		if ($hour > 23 || $minute > 59 || $second > 59) {
			return null;
		}
		if ($offset !== '' && $offset !== 'Z'
			&& preg_match('/^([+-])(\d{2}):?(\d{2})$/', $offset, $om)
			&& ((int)$om[2] > 23 || (int)$om[3] > 59)) {
			return null;
		}

		$hasExplicitOffset = $offset !== '';
		try {
			return new \DateTimeImmutable(
				str_replace(' ', 'T', $value),
				$hasExplicitOffset ? null : $userTimeZone,
			);
		} catch (\Throwable) {
			return null;
		}
	}
}
