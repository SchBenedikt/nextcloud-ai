<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\EvaAi\Service\CalendarService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * Calendar service regressions for the calendar/confirmation issue batch:
 * #995 unknown calendar filters, #996 long-running recurrences,
 * #997 occurrence override metadata, #1007 edit validation,
 * #1008 German relative dates and #1011 occurrence vs series scope.
 */
final class CalendarServiceTest extends TestCase {
	private const USER = 'alice';

	protected function setUp(): void {
		parent::setUp();
		// CalDavBackend ships with the DAV app; without a Nextcloud checkout
		// (NEXTCLOUD_ROOT) or the app the class cannot be autoloaded.
		if (!class_exists(CalDavBackend::class) || !interface_exists(IConfig::class)) {
			$this->markTestSkipped('Nextcloud DAV backend is not available');
		}
	}

	/** @param array<string,string> $objects uri => ICS */
	private function makeService(array $calendars, array $objects): CalendarService {
		$backend = $this->createMock(CalDavBackend::class);
		$backend->method('getCalendarsForUser')->willReturn($calendars);
		$backend->method('calendarQuery')->willReturnCallback(
			static fn(int $id, array $filters): array => array_keys($objects)
		);
		$backend->method('getCalendarObject')->willReturnCallback(
			static function (int $id, string $uri) use ($objects): ?array {
				return isset($objects[$uri]) ? ['calendardata' => $objects[$uri]] : null;
			}
		);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('Europe/Berlin');
		return new CalendarService($backend, $config);
	}

	/** Backend mock that also captures updateCalendarObject payloads. */
	private function makeRecordingService(array $calendars, array $objects, array &$writes): CalendarService {
		$backend = $this->createMock(CalDavBackend::class);
		$backend->method('getCalendarsForUser')->willReturn($calendars);
		$backend->method('calendarQuery')->willReturnCallback(
			static fn(int $id, array $filters): array => array_keys($objects)
		);
		$backend->method('getCalendarObject')->willReturnCallback(
			static function (int $id, string $uri) use ($objects): ?array {
				return isset($objects[$uri]) ? ['calendardata' => $objects[$uri]] : null;
			}
		);
		$backend->method('updateCalendarObject')->willReturnCallback(
			static function (int $id, string $uri, string $data) use (&$writes): void {
				$writes[] = ['uri' => $uri, 'data' => $data];
			}
		);
		$backend->method('deleteCalendarObject')->willReturnCallback(
			static function (int $id, string $uri) use (&$writes): void {
				$writes[] = ['uri' => $uri, 'deleted' => true];
			}
		);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('Europe/Berlin');
		return new CalendarService($backend, $config);
	}

	private function calendarRow(int $id, string $uri, string $name): array {
		return [
			'id' => $id,
			'uri' => $uri,
			'{DAV:}displayname' => $name,
			'principaluri' => 'principals/users/' . self::USER,
			'{http://owncloud.org/ns}read-only' => 0,
		];
	}

	private function vevent(string $uid, string $dtstart, string $dtend, string $summary, string $extra = ''): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\n"
			. "BEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:20260101T000000Z\r\n"
			. "DTSTART:{$dtstart}\r\nDTEND:{$dtend}\r\nSUMMARY:{$summary}\r\n"
			. $extra . "END:VEVENT\r\nEND:VCALENDAR\r\n";
	}

	// ------------------------------------------------------------------ #995

	public function testIssue995UnknownCalendarHintIsRejected(): void {
		$service = $this->makeService(
			[$this->calendarRow(1, 'personal', 'Personal'), $this->calendarRow(2, 'work', 'Work')],
			[]
		);
		$result = $service->listEvents(self::USER, [
			'calendar' => 'PersonalCalendar',
			'start_date' => '2026-01-01',
			'end_date' => '2026-01-31',
		]);
		self::assertFalse($result['ok']);
		self::assertStringContainsString('not found', (string)$result['error']);
	}

	public function testIssue995AllAliasAndValidHintStillWork(): void {
		$cals = [$this->calendarRow(1, 'personal', 'Personal'), $this->calendarRow(2, 'work', 'Work')];
		foreach (['', 'all', 'alle', '*', 'Personal', 'personal', '1'] as $hint) {
			$service = $this->makeService($cals, []);
			$result = $service->listEvents(self::USER, [
				'calendar' => $hint,
				'start_date' => '2026-01-01',
				'end_date' => '2026-01-31',
			]);
			self::assertTrue($result['ok'], 'hint "' . $hint . '" should resolve');
		}
	}

	// ------------------------------------------------------------------ #996

	public function testIssue996OldRecurringSeriesReachesCurrentWeek(): void {
		// Daily event since 2020: ~2500 occurrences, far beyond the old 500 cap.
		$ics = $this->vevent('daily', '20200101T090000Z', '20200101T093000Z', 'Daily standup',
			"RRULE:FREQ=DAILY\r\n");
		$service = $this->makeService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics]
		);
		$result = $service->listEvents(self::USER, [
			'start_date' => '2026-11-30',
			'end_date' => '2026-12-07',
		]);
		self::assertTrue($result['ok']);
		$events = $result['result']['events'];
		self::assertNotEmpty($events, 'recent occurrences of an old daily series must not be cut off');
		foreach ($events as $event) {
			self::assertGreaterThanOrEqual('2026-11-30', (string)$event['start']);
			self::assertLessThanOrEqual('2026-12-08', (string)$event['start']);
		}
	}

	// ------------------------------------------------------------------ #997

	public function testIssue997OverrideOccurrenceUsesItsOwnMetadata(): void {
		$master = "BEGIN:VEVENT\r\nUID:series\r\nDTSTAMP:20260101T000000Z\r\n"
			. "DTSTART:20260101T100000Z\r\nDTEND:20260101T110000Z\r\n"
			. "SUMMARY:Master title\r\nLOCATION:Room A\r\n"
			. "RRULE:FREQ=DAILY\r\nEND:VEVENT\r\n";
		$override = "BEGIN:VEVENT\r\nUID:series\r\nDTSTAMP:20260101T000000Z\r\n"
			. "RECURRENCE-ID:20260103T100000Z\r\n"
			. "DTSTART:20260103T100000Z\r\nDTEND:20260103T110000Z\r\n"
			. "SUMMARY:Moved title\r\nLOCATION:Room B\r\nEND:VEVENT\r\n";
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\n" . $master . $override . "END:VCALENDAR\r\n";
		$service = $this->makeService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics]
		);
		$result = $service->listEvents(self::USER, [
			'start_date' => '2026-01-03',
			'end_date' => '2026-01-05',
		]);
		self::assertTrue($result['ok']);
		$events = $result['result']['events'];
		self::assertCount(2, $events);
		$byStart = [];
		foreach ($events as $event) {
			$byStart[(string)$event['start']] = $event;
		}
		$moved = $byStart['2026-01-03T10:00:00Z'] ?? null;
		$normal = $byStart['2026-01-04T10:00:00Z'] ?? null;
		self::assertNotNull($moved);
		self::assertNotNull($normal);
		self::assertSame('Moved title', $moved['title']);
		self::assertSame('Room B', $moved['location']);
		self::assertSame('Master title', $normal['title']);
		self::assertSame('Room A', $normal['location']);
	}

	// ---------------------------------------------------------------- #1007

	public function testIssue1007UpdateRejectsEndBeforeStartAndKeepsOriginal(): void {
		$ics = $this->vevent('ev1', '20260101T100000Z', '20260101T110000Z', 'Meeting');
		$writes = [];
		$service = $this->makeRecordingService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics],
			$writes
		);
		$result = $service->updateEvent(self::USER, [
			'event_id' => 'personal/ev.ics',
			'start' => '2026-01-01T12:00:00Z',
		]);
		self::assertFalse($result['ok']);
		self::assertSame([], $writes, 'invalid edit must not reach the backend');
	}

	public function testIssue1007UpdateRejectsMixedAllDayAndTimed(): void {
		$ics = $this->vevent('ev1', '20260101T100000Z', '20260101T110000Z', 'Meeting');
		$writes = [];
		$service = $this->makeRecordingService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics],
			$writes
		);
		// Moving only the start to a plain date would leave DTSTART as DATE
		// while DTEND stays DATE-TIME.
		$result = $service->updateEvent(self::USER, [
			'event_id' => 'personal/ev.ics',
			'start' => '2026-01-02',
		]);
		self::assertFalse($result['ok']);
		self::assertSame([], $writes);
	}

	public function testIssue1007ValidTimeEditIsPersisted(): void {
		$ics = $this->vevent('ev1', '20260101T100000Z', '20260101T110000Z', 'Meeting');
		$writes = [];
		$service = $this->makeRecordingService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics],
			$writes
		);
		$result = $service->updateEvent(self::USER, [
			'event_id' => 'personal/ev.ics',
			'start' => '2026-01-01T09:00:00Z',
			'end' => '2026-01-01T10:00:00Z',
		]);
		self::assertTrue($result['ok']);
		self::assertCount(1, $writes);
		self::assertStringContainsString('DTSTART:20260101T090000Z', $writes[0]['data']);
		self::assertStringContainsString('DTEND:20260101T100000Z', $writes[0]['data']);
	}

	public function testIssue1006SummaryOnlyUpdatePreservesOtherProperties(): void {
		$ics = $this->vevent('ev1', '20260101T100000Z', '20260101T110000Z', 'Meeting',
			"LOCATION:Room 4\r\nDESCRIPTION:Bring slides\r\nCATEGORIES:arbeit\r\n"
			. "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT15M\r\nDESCRIPTION:Meeting\r\nEND:VALARM\r\n");
		$writes = [];
		$service = $this->makeRecordingService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics],
			$writes
		);
		$result = $service->updateEvent(self::USER, [
			'event_id' => 'personal/ev.ics',
			'summary' => 'Renamed meeting',
		]);
		self::assertTrue($result['ok']);
		$data = $writes[0]['data'];
		self::assertStringContainsString('SUMMARY:Renamed meeting', $data);
		self::assertStringContainsString('LOCATION:Room 4', $data);
		self::assertStringContainsString('DESCRIPTION:Bring slides', $data);
		self::assertStringContainsString('CATEGORIES:arbeit', $data);
		self::assertStringContainsString('VALARM', $data);
	}

	public function testIssue1007CreateRejectsMixedAllDayAndTimed(): void {
		$service = $this->makeService([$this->calendarRow(1, 'personal', 'Personal')], []);
		// Need a writable-calendar create path: createEvent writes via
		// createCalendarObject which the plain mock leaves unconfigured (null).
		$backend = $this->createMock(CalDavBackend::class);
		$backend->method('getCalendarsForUser')->willReturn([$this->calendarRow(1, 'personal', 'Personal')]);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('Europe/Berlin');
		$service = new CalendarService($backend, $config);
		$result = $service->createEvent(self::USER, [
			'summary' => 'Mixed',
			'start' => '2026-01-01',
			'end' => '2026-01-02T10:00:00',
		]);
		self::assertFalse($result['ok']);
		self::assertStringContainsString('all-day', (string)$result['error']);
	}

	// ------------------------------------------------------------------ #1008

	public function testIssue1008GermanMonthAndCaseInsensitiveUnits(): void {
		$service = new CalendarService(
			$this->createMock(CalDavBackend::class),
			$this->createMock(IConfig::class)
		);
		$ref = new \ReflectionClass(CalendarService::class);
		$german = $ref->getMethod('germanToEnglish');
		$parse = $ref->getMethod('parseTime');

		self::assertSame('+2 hours', $german->invoke($service, 'in 2 Stunden'));
		self::assertSame('+2 hours', $german->invoke($service, 'IN 2 STUNDEN'));
		self::assertSame('+2 minutes', $german->invoke($service, 'in 2 Minuten'));
		self::assertSame('+2 minutes', $german->invoke($service, 'in 2 MINUTEN'));
		self::assertSame('+3 days', $german->invoke($service, 'in 3 Tage'));
		self::assertSame('+3 days', $german->invoke($service, 'in 3 TAGE'));

		// German and English expressions must resolve to the same instant.
		$allDayDe = false;
		$allDayEn = false;
		$de = $parse->invokeArgs($service, ['15. Mai 2027 10:00', self::USER, &$allDayDe]);
		$en = $parse->invokeArgs($service, ['15. May 2027 10:00', self::USER, &$allDayEn]);
		self::assertInstanceOf(\DateTimeImmutable::class, $de);
		self::assertSame($en->getTimestamp(), $de->getTimestamp());
		self::assertSame('2027-05-15', $de->format('Y-m-d'));
	}

	// ---------------------------------------------------------------- #1011

	public function testIssue1011RecurringOccurrencesGetScopedIds(): void {
		$ics = $this->vevent('daily', '20260101T090000Z', '20260101T093000Z', 'Daily',
			"RRULE:FREQ=DAILY\r\n");
		$service = $this->makeService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics]
		);
		$result = $service->listEvents(self::USER, [
			'start_date' => '2026-01-05',
			'end_date' => '2026-01-06',
		]);
		self::assertTrue($result['ok']);
		$events = $result['result']['events'];
		self::assertNotEmpty($events);
		$event = $events[0];
		self::assertTrue($event['recurring']);
		self::assertSame('personal/ev.ics', $event['series_id']);
		self::assertStringContainsString('#occ=20260105T090000Z', (string)$event['id']);
	}

	public function testIssue1011OccurrenceUpdateWritesOverrideOnly(): void {
		$ics = $this->vevent('daily', '20260101T090000Z', '20260101T093000Z', 'Daily',
			"RRULE:FREQ=DAILY\r\nLOCATION:Office\r\n");
		$writes = [];
		$service = $this->makeRecordingService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics],
			$writes
		);
		$result = $service->updateEvent(self::USER, [
			'event_id' => 'personal/ev.ics#occ=20260105T090000Z',
			'summary' => 'Only this day',
		]);
		self::assertTrue($result['ok'], json_encode($result));
		self::assertCount(1, $writes);
		$data = $writes[0]['data'];
		self::assertStringContainsString('RECURRENCE-ID:20260105T090000Z', $data);
		self::assertStringContainsString('SUMMARY:Only this day', $data);
		// The master VEVENT keeps its own summary and RRULE.
		self::assertStringContainsString('SUMMARY:Daily', $data);
		self::assertStringContainsString('RRULE:FREQ=DAILY', $data);
		self::assertStringNotContainsString('RRULE:FREQ=DAILY\r\nLOCATION', $data); // sanity
	}

	public function testIssue1011SeriesScopeBypassesOccurrenceFragment(): void {
		$ics = $this->vevent('daily', '20260101T090000Z', '20260101T093000Z', 'Daily',
			"RRULE:FREQ=DAILY\r\n");
		$writes = [];
		$service = $this->makeRecordingService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics],
			$writes
		);
		$result = $service->updateEvent(self::USER, [
			'event_id' => 'personal/ev.ics#occ=20260105T090000Z',
			'scope' => 'series',
			'summary' => 'Whole series',
		]);
		self::assertTrue($result['ok'], json_encode($result));
		$data = $writes[0]['data'];
		self::assertStringContainsString('SUMMARY:Whole series', $data);
		self::assertStringNotContainsString('RECURRENCE-ID', $data);
	}

	public function testIssue1011OccurrenceDeleteAddsExDate(): void {
		$ics = $this->vevent('daily', '20260101T090000Z', '20260101T093000Z', 'Daily',
			"RRULE:FREQ=DAILY\r\n");
		$writes = [];
		$service = $this->makeRecordingService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics],
			$writes
		);
		$result = $service->deleteEvent(self::USER, [
			'event_id' => 'personal/ev.ics#occ=20260105T090000Z',
		]);
		self::assertTrue($result['ok'], json_encode($result));
		self::assertCount(1, $writes);
		self::assertArrayNotHasKey('deleted', $writes[0]);
		self::assertStringContainsString('EXDATE:20260105T090000Z', $writes[0]['data']);
		self::assertStringContainsString('RRULE:FREQ=DAILY', $writes[0]['data']);
	}

	public function testIssue1011SeriesDeleteRemovesWholeObject(): void {
		$ics = $this->vevent('daily', '20260101T090000Z', '20260101T093000Z', 'Daily',
			"RRULE:FREQ=DAILY\r\n");
		$writes = [];
		$service = $this->makeRecordingService(
			[$this->calendarRow(1, 'personal', 'Personal')],
			['ev.ics' => $ics],
			$writes
		);
		$result = $service->deleteEvent(self::USER, [
			'event_id' => 'personal/ev.ics#occ=20260105T090000Z',
			'scope' => 'series',
		]);
		self::assertTrue($result['ok'], json_encode($result));
		self::assertSame([['uri' => 'ev.ics', 'deleted' => true]], $writes);
	}
}
