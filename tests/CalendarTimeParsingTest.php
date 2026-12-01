<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Service\CalendarTimeParser;
use PHPUnit\Framework\TestCase;

final class CalendarTimeParsingTest extends TestCase {
	private function parse(string $value): \DateTimeImmutable {
		$result = CalendarTimeParser::parseIsoDateTime($value, new \DateTimeZone('Europe/Berlin'));
		self::assertInstanceOf(\DateTimeImmutable::class, $result);
		return $result;
	}

	public function testZuluTimestampRemainsUtcForNonUtcUsers(): void {
		$actual = $this->parse('2030-07-01T10:00:00Z');
		self::assertSame((new \DateTimeImmutable('2030-07-01T10:00:00Z'))->getTimestamp(), $actual->getTimestamp());
		self::assertSame(0, $actual->getOffset());
	}

	public function testEquivalentExplicitUtcFormatsRepresentTheSameInstant(): void {
		$values = [
			'2030-07-01T10:00:00Z',
			'2030-07-01T10:00Z',
			'2030-07-01T10:00:00+00:00',
		];
		$instants = array_map(fn(string $value): int => $this->parse($value)->getTimestamp(), $values);
		self::assertCount(1, array_unique($instants));
	}

	public function testTimestampWithoutOffsetUsesTheUsersTimezone(): void {
		$local = $this->parse('2030-07-01T10:00:00');
		self::assertSame('Europe/Berlin', $local->getTimezone()->getName());
		self::assertSame(7200, $local->getOffset());
	}

	/**
	 * Issue #972: PHP's DateTimeImmutable silently normalizes impossible
	 * calendar dates (2026-02-30 -> 2026-03-02). The parser must reject them.
	 */
	public function testImpossibleCalendarDatesAreRejected(): void {
		foreach ([
			'2026-02-30T10:00:00Z',
			'2026-02-29T10:00:00Z',   // 2026 is not a leap year
			'2026-13-01T10:00:00Z',
			'2026-00-10T10:00:00Z',
			'2026-01-32T10:00:00Z',
		] as $value) {
			self::assertNull(
				CalendarTimeParser::parseIsoDateTime($value, new \DateTimeZone('Europe/Berlin')),
				$value . ' must be rejected, not normalized'
			);
		}
	}

	public function testImpossibleTimesAndOffsetsAreRejected(): void {
		foreach ([
			'2026-11-30T25:00:00Z',
			'2026-11-30T10:60:00Z',
			'2026-11-30T10:00:60Z',
			'2026-11-30T10:00:00+25:00',
			'2026-11-30T10:00:00+02:75',
		] as $value) {
			self::assertNull(
				CalendarTimeParser::parseIsoDateTime($value, new \DateTimeZone('Europe/Berlin')),
				$value . ' must be rejected, not normalized'
			);
		}
	}

	public function testValidLeapDayAndOffsetsStillParse(): void {
		$leap = CalendarTimeParser::parseIsoDateTime('2024-02-29T10:00:00Z', new \DateTimeZone('Europe/Berlin'));
		self::assertInstanceOf(\DateTimeImmutable::class, $leap);
		self::assertSame('2024-02-29', $leap->format('Y-m-d'));

		$offset = CalendarTimeParser::parseIsoDateTime('2030-07-01T10:00:00+05:30', new \DateTimeZone('Europe/Berlin'));
		self::assertInstanceOf(\DateTimeImmutable::class, $offset);
		self::assertSame(19800, $offset->getOffset());
		self::assertSame((new \DateTimeImmutable('2030-07-01T10:00:00+05:30'))->getTimestamp(), $offset->getTimestamp());
	}
}
