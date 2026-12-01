<?php

declare(strict_types=1);

namespace OCA\EvaAi\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCP\IConfig;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\EventIterator;

/**
 * Kalender-Zugriff für die KI: Kalender auflisten, Termine erstellen,
 * ändern und Termine löschen über den CalDAV-Backend (eigener Benutzer).
 */
class CalendarService {
    private const MAX_TASK_RESULTS = 500;
    public function __construct(
        private CalDavBackend $backend,
        private IConfig $config
    ) {
    }

    /** Zeitzone des Nutzers (Fallback: Europe/Berlin), als DateTimeZone. */
    private function userTimeZone(string $userId): \DateTimeZone {
        $tz = $this->config->getUserValue($userId, 'core', 'timezone', 'Europe/Berlin');
        try {
            return new \DateTimeZone($tz !== '' ? $tz : 'Europe/Berlin');
        } catch (\Throwable $e) {
            return new \DateTimeZone('Europe/Berlin');
        }
    }

    private function principal(string $userId): string {
        return 'principals/users/' . $userId;
    }

    /** @return array<int,array{id:int,uri:string,displayname:string,color?:string,principaluri:string,readOnly:bool}> */
    public function calendars(string $userId): array {
        $out = [];
        $seen = [];
        foreach ($this->allCalendarPrincipals($userId) as $principal) {
            foreach ($this->backend->getCalendarsForUser($principal) as $cal) {
                $calendarId = (int)($cal['id'] ?? 0);
                if ($calendarId <= 0 || isset($seen[$calendarId])) continue;
                $seen[$calendarId] = true;
                $out[] = [
                    'id' => $calendarId,
                    'uri' => (string)$cal['uri'],
			        'displayname' => (string)($cal['{DAV:}displayname'] ?? $cal['uri']),
                    'color' => (string)($cal['{http://apple.com/ns/ical/}calendar-color'] ?? ''),
                    'principaluri' => (string)($cal['principaluri'] ?? $principal),
                    'readOnly' => (int)($cal['{http://owncloud.org/ns}read-only'] ?? 0) === 1,
                ];
            }
        }
        return $out;
    }

    /**
     * Whether the current user may mutate a calendar. Personal calendars (own
     * principal), group/circle calendars (membership) and shared calendars with
     * an explicit write grant (read-only flag 0) are writable. Read-only shared
     * and system/subscription calendars are rejected before any DAV mutation
     * (Issue #11).
     */
    private function calendarWritable(array $cal, string $userId): bool {
        $principal = (string)($cal['principaluri'] ?? '');
        if ($principal === 'principals/users/' . $userId) {
            return true;
        }
        if (str_starts_with($principal, 'principals/groups/')
            || str_starts_with($principal, 'principals/circles/')) {
            // Group/circle calendars: membership implies write access.
            return true;
        }
        // Shared calendar: writable only with an explicit write grant.
        return !$cal['readOnly'];
    }

    /**
     * Alle Kalender-Prinzipalen, auf die der Nutzer Zugriff hat:
     * eigene, geteilte, Gruppen-Kalender sowie das System-Subskriptions-Ende.
     * @return list<string>
     */
    private function allCalendarPrincipals(string $userId): array {
        // CalDavBackend::getCalendarsForUser() already expands group, circle
        // and explicitly shared calendars for a user. Querying those
        // principals separately can return incomplete/duplicate rows and may
        // bypass the sharing ACL resolution. Keep one canonical principal.
        return ['principals/users/' . $userId];
    }

    /** @return array{id:int,uri:string,displayname:string,color?:string,principaluri:string,readOnly:bool}|null */
    private function resolveCalendar(string $userId, ?string $hint, bool $writableOnly = false): ?array {
        $cals = $this->calendars($userId);
        $hint = trim((string)$hint);
        if ($hint === '' || in_array(mb_strtolower($hint), ['all', 'alle', '*'], true)) {
            $hint = '';
        }
        // Default write target: the user's personal (own principal) calendar.
        if ($hint === null || $hint === '') {
            foreach ($cals as $cal) {
                if (($cal['principaluri'] ?? '') === 'principals/users/' . $userId
                    && (!$writableOnly || $this->calendarWritable($cal, $userId))) {
                    return $cal;
                }
            }
            foreach ($cals as $cal) {
                if (!$writableOnly || $this->calendarWritable($cal, $userId)) {
                    return $cal;
                }
            }
            return null;
        }
        foreach ($cals as $cal) {
            if ($hint === (string)$cal['id'] || strcasecmp($hint, (string)$cal['uri']) === 0 || strcasecmp($hint, (string)$cal['displayname']) === 0) {
                return $cal;
            }
        }
        return null;
    }

    private function parseTime(string $val, string $userId, bool &$allDay): ?\DateTimeImmutable {
        $val = trim($val);
        if ($val === '') {
            return null;
        }
        $tz = $this->userTimeZone($userId);

        // Nur Datum -> Ganztages-Termin
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
            $allDay = true;
            return \DateTimeImmutable::createFromFormat('!Y-m-d', $val) ?: null;
        }
        if (preg_match('/^\d{1,2}\.\d{1,2}\.\d{4}$/', $val)) {
            $allDay = true;
            return \DateTimeImmutable::createFromFormat('!d.m.Y', $val) ?: null;
        }
        // Explicit ISO offsets describe absolute instants; Z always means UTC.
        $isoDateTime = CalendarTimeParser::parseIsoDateTime($val, $tz);
        if ($isoDateTime !== null) {
            return $isoDateTime;
        }
        // Datum mit Uhrzeit: deutsche + ISO-Schreibweisen
        $formats = [
            '!d.m.Y H:i', '!d.m.Y H:i:s', '!d.m.Y-H:i', '!d.m.Y. H:i', '!d.m.Y., H:i',
            '!Y-m-d H:i', '!Y-m-d H:i:s', '!d/m/Y H:i', '!d.m.Y G:i',
        ];
        foreach ($formats as $f) {
            $d = \DateTimeImmutable::createFromFormat('!' . ltrim($f, '!'), $val, $tz);
            if ($d !== false) {
                $errs = \DateTimeImmutable::getLastErrors();
                if ($errs === false || ($errs['warning_count'] ?? 0) === 0) {
                    return $d;
                }
            }
        }
        // Relative Angaben wie "morgen 14:00", "nächste Woche Mittwoch 09:30", "in 2 Stunden"
        // Wichtig: mit expliziter Zeitzone parsen, sonst gilt die Server-UTC-Zeitzone!
        $rel = $this->germanToEnglish($val);
        try {
            $d = new \DateTimeImmutable($rel, $tz);
            return $d;
        } catch (\Throwable $e) {
            // Fallback: strtotime (Default-Zeitzone des Servers)
            $ts = @strtotime($rel);
            if ($ts !== false) {
                $d = \DateTimeImmutable::createFromFormat('U', (string)$ts);
                if ($d !== false) {
                    return $d->setTimezone($tz);
                }
            }
        }
        // Wochentag-Präfix wie "Dienstag, 25.08.2026 14:00" abstreifen
        $val2 = preg_replace('/^[a-zA-ZäöüÄÖÜ]+\s*[,.]?\s*/', '', $val, 1);
        if ($val2 !== $val) {
            $d = $this->parseTime($val2, $userId, $allDay);
            if ($d !== null) {
                return $d;
            }
        }
        return null;
    }

    /** Übersetzt deutsche Zeitangaben in Formate, die strtotime versteht. */
    private function germanToEnglish(string $val): string {
        $v = trim((string)preg_replace('/\s+/', ' ', $val));
        if (preg_match('/^in (\d+) (minuten?|stunde(?:n)?|tag(?:e|en)?)(?:\s*um\s*(\d{1,2}:\d{2}))?$/i', $v, $m)) {
            // The regex is case-insensitive but the captured unit keeps its
            // original casing ("Stunden", "MINUTEN"), so normalize before the
            // case-sensitive prefix checks below.
            $parts = mb_strtolower($m[2]);
            $suffix = isset($m[3]) ? ' ' . $m[3] : '';
            if (str_starts_with($parts, 'm')) {
                return '+' . (int)$m[1] . ' minutes' . $suffix;
            }
            if (str_starts_with($parts, 's')) {
                return '+' . (int)$m[1] . ' hours' . $suffix;
            }
            return '+' . (int)$m[1] . ' days' . $suffix;
        }
        $words = [
            'übermorgen' => '+2 days', 'uebermorgen' => '+2 days',
            'gestern' => 'yesterday', 'heute' => 'today', 'morgen' => 'tomorrow',
            'nächste woche' => 'next week', 'naechste woche' => 'next week',
            'nächste' => 'next', 'naechste' => 'next',
            'montag' => 'monday', 'dienstag' => 'tuesday', 'mittwoch' => 'wednesday',
            'donnerstag' => 'thursday', 'freitag' => 'friday', 'samstag' => 'saturday', 'sonntag' => 'sunday',
            'januar' => 'january', 'februar' => 'february', 'märz' => 'march', 'maerz' => 'march',
            'april' => 'april', 'mai' => 'may',
            'juni' => 'june', 'juli' => 'july', 'august' => 'august', 'september' => 'september',
            'oktober' => 'october', 'november' => 'november', 'dezember' => 'december',
        ];
        $res = '';
        foreach (preg_split('/\s+/', $v) as $tok) {
            $low = mb_strtolower($tok);
            if (isset($words[$low])) {
                $res .= ' ' . $words[$low];
            } elseif ($low === 'um' || $low === 'uhr') {
                continue;
            } else {
                $res .= ' ' . $tok;
            }
        }
        return trim($res);
    }

    private function buildIcs(string $uid, array $args, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end, bool $allDay): string {
        $vc = new VCalendar();
        $ve = $vc->add('VEVENT');
        $ve->add('UID', $uid);
        $ve->add('DTSTAMP', new \DateTimeImmutable('now'));
        if ($start !== null) {
            if ($allDay) {
                $ve->add('DTSTART', $start->format('Ymd'));
            } else {
                $ve->add('DTSTART', $start->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'));
            }
        }
        if ($end !== null) {
            if ($allDay) {
                $ve->add('DTEND', $end->format('Ymd'));
            } else {
                $ve->add('DTEND', $end->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'));
            }
        }
        $ve->add('SUMMARY', (string)($args['summary'] ?? ''));
        if (($args['location'] ?? '') !== '') {
            $ve->add('LOCATION', (string)$args['location']);
        }
        if (($args['description'] ?? '') !== '') {
            $ve->add('DESCRIPTION', (string)$args['description']);
        }
        if (($args['categories'] ?? '') !== '') {
            $ve->add('CATEGORIES', (string)$args['categories']);
        }
        $reminder = max(0, (int)($args['reminder_minutes'] ?? 0));
        if ($reminder > 0) {
            $alm = $ve->add('VALARM');
            $alm->add('ACTION', 'DISPLAY');
            $alm->add('TRIGGER', '-PT' . $reminder . 'M');
            $alm->add('DESCRIPTION', (string)($args['summary'] ?? ''));
        }
        return $vc->serialize();
    }

    /** @return array{ok:true,result:array}|array{ok:false,error:string} */
    public function listEvents(string $userId, array $args): array {
        // Reading without an explicit calendar must include every calendar the
        // user can see, including shared/read-only calendars. The old code
        // resolved an empty hint through the first personal calendar, so
        // events in shared calendars silently disappeared from answers.
        $calendarHint = trim((string)($args['calendar'] ?? ''));
        $hintIsAll = $calendarHint === '' || in_array(mb_strtolower($calendarHint), ['all', 'alle', '*'], true);
        if ($hintIsAll) {
            $cals = $this->calendars($userId);
        } else {
            // An explicit calendar hint that resolves to nothing must fail
            // loudly; silently falling back to every calendar would return
            // unrelated events for a misspelled name.
            $cal = $this->resolveCalendar($userId, $calendarHint);
            if ($cal === null) {
                return ['ok' => false, 'error' => 'Calendar not found: ' . $calendarHint];
            }
            $cals = [$cal];
        }
        if ($cals === []) {
            return ['ok' => false, 'error' => 'No calendar found for this user'];
        }

        $allDay = false;
        $start = $this->parseTime((string)($args['start_date'] ?? ''), $userId, $allDay);
        $end = $this->parseTime((string)($args['end_date'] ?? ''), $userId, $allDay);
        // Komfort-Shortcut: days=N => ab heute N Tage nach vorn, past_days=N => N Tage zurück.
        $days = isset($args['days']) ? max(0, (int)$args['days']) : 0;
        $pastDays = isset($args['past_days']) ? max(0, (int)$args['past_days']) : 0;
        $tz = $this->userTimeZone($userId);
        if ($start === null && ($days > 0 || $pastDays > 0)) {
            $start = (new \DateTimeImmutable('today', $tz))->modify('-' . $pastDays . ' days');
        }
        if ($start === null) {
            $start = new \DateTimeImmutable('today', $tz);
        }
        if ($end === null && $days > 0) {
            $end = $start->modify('+' . $days . ' days');
        }
        if ($end === null) {
            $end = $start->modify('+60 days');
        }
        // Kategorie-Filter (kommagetrennt oder Array).
        $catFilter = [];
        if (isset($args['categories'])) {
            $cats = $args['categories'];
            if (is_array($cats)) {
                $catFilter = array_map(static fn($c) => strtolower(trim((string)$c)), $cats);
            } else {
                $catFilter = array_filter(array_map(static fn($c) => strtolower(trim($c)), explode(',', (string)$cats)));
            }
            $catFilter = array_values(array_unique($catFilter));
        }

        $events = [];
        foreach ($cals as $c) {
            foreach ($this->eventUrisInRange((int)$c['id'], $start, $end) as $uri) {
                $raw = $this->backend->getCalendarObject((int)$c['id'], $uri);
                if (!isset($raw['calendardata'])) {
                    continue;
                }
                try {
                    $v = Reader::read((string)$raw['calendardata']);
                } catch (\Throwable $e) {
                    continue;
                }
                foreach ($this->expandEvents($v, $start, $end, $userId) as $occurrence) {
                    $ve = $occurrence['event'];
                    $dtstart = $occurrence['start'];
                    $dtend = $occurrence['end'];
                    $isAllDay = $occurrence['all_day'];
                    if ($catFilter !== []) {
                        $catStr = strtolower((string)($ve->CATEGORIES ?? ''));
                        $catList = $catStr === '' ? [] : array_map('trim', explode(',', $catStr));
                        if (count(array_intersect($catFilter, $catList)) === 0) {
                            continue;
                        }
                    }
                    $isRecurring = !empty($occurrence['recurring']);
                    $seriesId = $c['uri'] . '/' . $uri;
                    $events[] = [
                        // Recurring occurrences get a unique id with an
                        // "#occ=" fragment so update/delete can target exactly
                        // one instance; "series_id" always addresses the whole
                        // recurring series.
                        'id' => $isRecurring
                            ? $seriesId . '#occ=' . $dtstart->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z')
                            : $seriesId,
                        'series_id' => $seriesId,
                        'recurring' => $isRecurring,
                        'calendar' => (string)$c['displayname'],
                        'title' => (string)($ve->SUMMARY ?? ''),
                        'start' => $this->formatEventDateTime($dtstart, $isAllDay),
                        'end' => $dtend ? $this->formatEventDateTime($dtend, $isAllDay) : null,
                        'all_day' => $isAllDay,
                        'location' => (string)($ve->LOCATION ?? ''),
                        'description' => (string)($ve->DESCRIPTION ?? ''),
                        'categories' => $ve->CATEGORIES ? array_map('trim', explode(',', (string)$ve->CATEGORIES)) : [],
                    ];
                }
            }
        }
        usort($events, static fn($a, $b) => strcmp((string)$a['start'], (string)$b['start']));
        return ['ok' => true, 'result' => ['events' => $events]];
    }

    /**
     * Expand one or more VEVENTs into bounded occurrences in the requested
     * range. EventIterator handles RRULE, RDATE, EXDATE and RECURRENCE-ID.
     * @return list<array{event:object,start:\DateTimeImmutable,end:?\DateTimeImmutable,all_day:bool,recurring:bool}>
     */
    private function expandEvents(VCalendar $calendar, \DateTimeImmutable $rangeStart, \DateTimeImmutable $rangeEnd, string $userId): array {
        $out = [];
        $seen = [];
        $tz = $this->userTimeZone($userId);
        foreach ($calendar->VEVENT as $event) {
            if (isset($event->{'RECURRENCE-ID'})) {
                continue;
            }
            try {
                $iterator = new EventIterator($calendar, (string)($event->UID ?? ''), $tz);
                // Manual iteration: foreach would call rewind() and undo the
                // fast-forward. Skipping occurrences that end before the
                // requested window lets a long-running series (e.g. daily
                // since years ago) still reach recent dates; the 500 cap then
                // only bounds occurrences inside/after the window.
                $iterator->rewind();
                $iterator->fastForward($rangeStart->modify('-1 second'));
                $count = 0;
                while ($iterator->valid()) {
                    if (++$count > 500) {
                        break;
                    }
                    $occurrenceStart = self::toImmutable($iterator->current());
                    if ($occurrenceStart > $rangeEnd) {
                        break;
                    }
                    $occurrenceEnd = $iterator->getDtEnd();
                    $occurrenceEnd = $occurrenceEnd ? self::toImmutable($occurrenceEnd) : null;
                    // Everything the iterator exposes is position-dependent,
                    // so capture it before advancing.
                    $occurrenceEvent = null;
                    $occurrenceDtStart = null;
                    if (!(($occurrenceEnd !== null && $occurrenceEnd < $rangeStart)
                        || ($occurrenceStart < $rangeStart && ($occurrenceEnd === null || $occurrenceEnd <= $rangeStart)))) {
                        // The iterator exposes the occurrence-specific VEVENT:
                        // RECURRENCE-ID overrides carry their own summary,
                        // location, times etc. instead of the master's values.
                        $occurrenceEvent = $iterator->getEventObject();
                        $occurrenceDtStart = $occurrenceEvent->DTSTART ?? $event->DTSTART;
                    }
                    $iterator->next();
                    if ($occurrenceEvent === null) {
                        continue;
                    }
                    $key = (string)($event->UID ?? '') . ':' . $occurrenceStart->getTimestamp();
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $out[] = [
                        'event' => $occurrenceEvent,
                        'start' => $occurrenceStart,
                        'end' => $occurrenceEnd,
                        'all_day' => $occurrenceDtStart ? !$occurrenceDtStart->hasTime() : false,
                        'recurring' => isset($event->RRULE) || isset($event->RDATE),
                    ];
                }
            } catch (\Throwable $e) {
                // Malformed recurrence rules must not make other calendar
                // entries unavailable; the master event is still useful.
                $start = $event->DTSTART ? $event->DTSTART->getDateTime($tz) : null;
                if ($start !== null && $start >= $rangeStart && $start <= $rangeEnd) {
                    $out[] = [
                        'event' => $event,
                        'start' => $start,
                        'end' => $event->DTEND ? $event->DTEND->getDateTime($tz) : null,
                        'all_day' => !$event->DTSTART->hasTime(),
                        'recurring' => isset($event->RRULE) || isset($event->RDATE),
                    ];
                }
            }
        }
        return $out;
    }

    /**
     * Serialize a parsed calendar date without claiming that a local wall
     * clock value is UTC. Timed values are converted to UTC before the Z
     * suffix is emitted; all-day values intentionally remain date-only.
     */
    private function formatEventDateTime(\DateTimeInterface $date, bool $allDay): string {
        if ($allDay) {
            return $date->format('Y-m-d');
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
    }

    /**
     * Ask the CalDAV backend to prefilter event objects by their effective
     * time range. Besides avoiding a full calendar scan, calendarQuery keeps
     * recurring masters whose occurrences overlap the requested interval.
     *
     * @return list<string> Calendar object URIs
     */
    private function eventUrisInRange(int $calendarId, \DateTimeImmutable $start, \DateTimeImmutable $end): array {
        $uris = $this->backend->calendarQuery($calendarId, [
            'name' => 'VCALENDAR',
            'prop-filters' => [],
            'comp-filters' => [[
                'name' => 'VEVENT',
                'is-not-defined' => false,
                'prop-filters' => [],
                'comp-filters' => [],
                'time-range' => [
                    'start' => $start,
                    'end' => $end,
                ],
            ]],
        ]);

        return array_values(array_filter(
            array_map(static fn($uri): string => (string)$uri, $uris),
            static fn(string $uri): bool => $uri !== ''
        ));
    }

    /** @return array{ok:true,result:array}|array{ok:false,error:string} */
    public function createEvent(string $userId, array $args): array {
        $summary = trim((string)($args['summary'] ?? ''));
        if ($summary === '') {
            return ['ok' => false, 'error' => 'Event summary required'];
        }
        $cal = $this->resolveCalendar($userId, (string)($args['calendar'] ?? ''), true);
        if ($cal === null) {
            return ['ok' => false, 'error' => 'No writable calendar found. Create events only in your own calendars.'];
        }
        // Start and end must agree on being all-day dates or date-times;
        // parseTime reports the detected type through the by-ref flag, so
        // track each endpoint separately instead of sharing one flag.
        $allDayStart = false;
        $start = $this->parseTime((string)($args['start'] ?? ''), $userId, $allDayStart);
        if ($start === null) {
            return ['ok' => false, 'error' => 'Start date/time required. Examples: "2026-08-09T16:00:00Z", "03.08.2026 15:00", "morgen 10:00", "2026-08-09" (all-day).'];
        }
        $endInput = trim((string)($args['end'] ?? ''));
        // parseTime only ever raises the flag to true, so each endpoint gets
        // its own fresh flag starting at false.
        $allDayEnd = false;
        $end = null;
        if ($endInput !== '') {
            $end = $this->parseTime($endInput, $userId, $allDayEnd);
            if ($end === null) {
                return ['ok' => false, 'error' => 'Invalid end date/time.'];
            }
            if ($allDayEnd !== $allDayStart) {
                return ['ok' => false, 'error' => 'Start and end must both be all-day dates or both include a time.'];
            }
        }
        $allDay = $allDayStart;
        if ($end === null && isset($args['duration_minutes'])) {
            $mins = max(1, min(24 * 60, (int)$args['duration_minutes']));
            $end = $allDay ? $start->modify('+1 day') : $start->modify('+' . $mins . ' minutes');
        }
        if ($end === null) {
            $end = $allDay ? $start->modify('+1 day') : $start->modify('+1 hour');
        }
        if ($end <= $start) {
            $end = $allDay ? $start->modify('+1 day') : $start->modify('+1 hour');
        }
        $uid = 'ai-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
        $ics = $this->buildIcs($uid, $args, $start, $end, $allDay);
        try {
            $this->backend->createCalendarObject((int)$cal['id'], $uid . '.ics', $ics);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Calendar write failed: ' . $e->getMessage()];
        }
        return [
            'ok' => true,
            'result' => [
                'event' => ['id' => $cal['uri'] . '/' . $uid . '.ics', 'title' => $summary, 'calendar' => (string)$cal['displayname']],
            ],
        ];
    }

    /**
     * Split a list_calendar_events id into [calendar object id, occurrence
     * start timestamp]. Recurring occurrences carry "#occ=YYYYMMDDTHHMMSSZ".
     * @return array{0:string,1:?int}
     */
    private function splitOccurrenceId(string $id): array {
        if (preg_match('/^(.*)#occ=(\d{8}T\d{6}Z)$/', $id, $m)) {
            $ts = \DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $m[2], new \DateTimeZone('UTC'));
            if ($ts !== false) {
                return [$m[1], $ts->getTimestamp()];
            }
        }
        return [$id, null];
    }

    /** The VEVENT that defines the series (no RECURRENCE-ID), or the first one. */
    private function masterEvent(VCalendar $v) {
        $first = null;
        foreach ($v->VEVENT as $ve) {
            if ($first === null) {
                $first = $ve;
            }
            if (!isset($ve->{'RECURRENCE-ID'})) {
                return $ve;
            }
        }
        return $first;
    }

    private function isRecurringEvent($ve): bool {
        return $ve !== null && (isset($ve->RRULE) || isset($ve->RDATE));
    }

    /**
     * Apply the mutable event fields from $args to $ve. Returns an error
     * string on invalid input, null on success. Only keys present in $args
     * are touched, so partial updates never clear unrelated properties.
     */
    private function applyEventFields($ve, array $args, string $userId): ?string {
        if (isset($args['summary']) && (string)$args['summary'] !== '') {
            $ve->SUMMARY = (string)$args['summary'];
        }
        if (array_key_exists('location', $args)) {
            if ((string)$args['location'] === '') {
                unset($ve->LOCATION);
            } else {
                $ve->LOCATION = (string)$args['location'];
            }
        }
        if (array_key_exists('description', $args)) {
            if ((string)$args['description'] === '') {
                unset($ve->DESCRIPTION);
            } else {
                $ve->DESCRIPTION = (string)$args['description'];
            }
        }
        if (array_key_exists('categories', $args)) {
            if (trim((string)$args['categories']) === '') {
                unset($ve->CATEGORIES);
            } else {
                $ve->CATEGORIES = (string)$args['categories'];
            }
        }
        if (isset($args['start']) && (string)$args['start'] !== '') {
            $allDay = false;
            $start = $this->parseTime((string)$args['start'], $userId, $allDay);
            if ($start === null) {
                return 'Invalid start time';
            }
            $ve->remove('DTSTART');
            $ve->add('DTSTART', $allDay ? $start->format('Ymd') : $start->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'));
        }
        if (isset($args['end']) && (string)$args['end'] !== '') {
            $allDay = false;
            $end = $this->parseTime((string)$args['end'], $userId, $allDay);
            if ($end === null) {
                return 'Invalid end time';
            }
            $ve->remove('DTEND');
            $ve->add('DTEND', $allDay ? $end->format('Ymd') : $end->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'));
        }
        if (array_key_exists('reminder_minutes', $args)) {
            while ($ve->VALARM) {
                $ve->remove('VALARM');
            }
            $reminder = max(0, (int)$args['reminder_minutes']);
            if ($reminder > 0) {
                $alm = $ve->add('VALARM');
                $alm->add('ACTION', 'DISPLAY');
                $alm->add('TRIGGER', '-PT' . $reminder . 'M');
                $alm->add('DESCRIPTION', (string)$ve->SUMMARY);
            }
        }
        return null;
    }

    private function eventTimesChanged(array $args): bool {
        return (isset($args['start']) && trim((string)$args['start']) !== '')
            || (isset($args['end']) && trim((string)$args['end']) !== '');
    }

    /**
     * Validate the effective DTSTART/DTEND pair after an edit: both must be
     * the same value type (all-day DATE or DATE-TIME) and end must be after
     * start. Returns an error string or null.
     */
    private function validateEventRange($ve, string $userId): ?string {
        $dtStart = $ve->DTSTART ?? null;
        $dtEnd = $ve->DTEND ?? null;
        if ($dtStart === null || $dtEnd === null) {
            return null;
        }
        if ($dtStart->hasTime() !== $dtEnd->hasTime()) {
            return 'Refusing to save: start and end must both be all-day dates or both include a time.';
        }
        $tz = $this->userTimeZone($userId);
        $start = $dtStart->getDateTime($tz);
        $end = $dtEnd->getDateTime($tz);
        if ($start === null || $end === null || $end <= $start) {
            return 'Refusing to save: the end must be after the start.';
        }
        return null;
    }

    /** EventIterator yields DateTime or DateTimeImmutable depending on the vobject version. */
    private static function toImmutable(\DateTimeInterface $d): \DateTimeImmutable {
        return $d instanceof \DateTimeImmutable ? $d : \DateTimeImmutable::createFromMutable($d);
    }

    /**
     * Find one occurrence of a recurring event by its start timestamp.
     * @return array{0:\DateTimeImmutable,1:?\DateTimeImmutable}|null [start, end]
     */
    private function findOccurrence(VCalendar $v, string $uid, int $occurrenceTs, \DateTimeZone $tz): ?array {
        try {
            $iterator = new EventIterator($v, $uid, $tz);
            $target = (new \DateTimeImmutable('@' . $occurrenceTs))->setTimezone($tz);
            // fastForward stops at the first occurrence whose end is past the
            // target; iterating forward from there is bounded and cheap.
            // Manual iteration is required: foreach would rewind() and undo
            // the fast-forward.
            $iterator->rewind();
            $iterator->fastForward($target->modify('-1 day'));
            $scanned = 0;
            while ($iterator->valid()) {
                if (++$scanned > 20000) {
                    return null;
                }
                $start = self::toImmutable($iterator->current());
                $end = $iterator->getDtEnd();
                $end = $end ? self::toImmutable($end) : null;
                $iterator->next();
                if ($start->getTimestamp() > $occurrenceTs) {
                    return null;
                }
                if ($start->getTimestamp() === $occurrenceTs) {
                    return [$start, $end];
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /** Remove existing RECURRENCE-ID overrides for one occurrence. */
    private function removeOverride(VCalendar $v, int $occurrenceTs, \DateTimeZone $tz): void {
        $stale = [];
        foreach ($v->VEVENT as $ve) {
            if (!isset($ve->{'RECURRENCE-ID'})) {
                continue;
            }
            try {
                $rid = $ve->{'RECURRENCE-ID'}->getDateTime($tz);
            } catch (\Throwable $e) {
                continue;
            }
            if ($rid !== null && $rid->getTimestamp() === $occurrenceTs) {
                $stale[] = $ve;
            }
        }
        foreach ($stale as $ve) {
            $v->remove($ve);
        }
    }

    /**
     * Re-express an occurrence instant in the timezone/value style of the
     * master's DTSTART so RECURRENCE-ID/EXDATE/DTSTART stay consistent.
     */
    private function zonedOccurrence($dtStart, \DateTimeImmutable $occStart, \DateTimeZone $userTz): \DateTimeImmutable {
        if ($dtStart === null || !$dtStart->hasTime()) {
            return $occStart->setTimezone($userTz);
        }
        $raw = (string)$dtStart->getValue();
        if (str_ends_with($raw, 'Z')) {
            return $occStart->setTimezone(new \DateTimeZone('UTC'));
        }
        $tzid = isset($dtStart['TZID']) ? (string)$dtStart['TZID'] : '';
        if ($tzid !== '') {
            try {
                return $occStart->setTimezone(new \DateTimeZone($tzid));
            } catch (\Throwable $e) {
                // fall through to floating
            }
        }
        return $occStart;
    }

    /**
     * Update a single occurrence of a recurring event by writing a
     * RECURRENCE-ID override VEVENT into the same calendar object. The
     * master and all other occurrences stay untouched.
     */
    private function updateOccurrence(VCalendar $v, $master, int $occurrenceTs, array $args, string $userId, array $cal, string $uri, string $rawId): array {
        $tz = $this->userTimeZone($userId);
        $occurrence = $this->findOccurrence($v, (string)($master->UID ?? ''), $occurrenceTs, $tz);
        if ($occurrence === null) {
            return ['ok' => false, 'error' => 'Occurrence not found in this recurring event.'];
        }
        [$occStart, $occEnd] = $occurrence;
        if (!isset($master->DTSTART)) {
            return ['ok' => false, 'error' => 'Event has no DTSTART; cannot address a single occurrence.'];
        }
        $zonedStart = $this->zonedOccurrence($master->DTSTART, $occStart, $tz);

        $override = clone $master;
        foreach (['RRULE', 'EXDATE', 'RDATE', 'EXRULE'] as $prop) {
            $override->remove($prop);
        }
        if (isset($override->DTSTART)) {
            $override->DTSTART->setDateTime($zonedStart, $override->DTSTART->isFloating());
        }
        if (isset($override->DTEND) && $occEnd !== null) {
            $override->DTEND->setDateTime(
                $this->zonedOccurrence($master->DTEND ?? null, $occEnd, $tz),
                $override->DTEND->isFloating()
            );
        }
        $recurId = clone $override->DTSTART;
        $recurId->name = 'RECURRENCE-ID';
        $override->add($recurId);

        $error = $this->applyEventFields($override, $args, $userId);
        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }
        if ($this->eventTimesChanged($args)) {
            $error = $this->validateEventRange($override, $userId);
            if ($error !== null) {
                return ['ok' => false, 'error' => $error];
            }
        }

        $this->removeOverride($v, $occurrenceTs, $tz);
        $v->add($override);

        try {
            $this->backend->updateCalendarObject((int)$cal['id'], $uri, $v->serialize());
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Calendar update failed: ' . $e->getMessage()];
        }
        return ['ok' => true, 'result' => ['event' => ['id' => $rawId, 'title' => (string)$override->SUMMARY]]];
    }

    /**
     * Delete a single occurrence of a recurring event by adding an EXDATE to
     * the master VEVENT (matching its DATE/DATE-TIME value type) and dropping
     * any override for that instance.
     */
    private function deleteOccurrence(VCalendar $v, $master, int $occurrenceTs, string $userId, array $cal, string $uri, string $rawId): array {
        $tz = $this->userTimeZone($userId);
        $occurrence = $this->findOccurrence($v, (string)($master->UID ?? ''), $occurrenceTs, $tz);
        if ($occurrence === null) {
            return ['ok' => false, 'error' => 'Occurrence not found in this recurring event.'];
        }
        [$occStart] = $occurrence;
        $dtStart = $master->DTSTART ?? null;
        if ($dtStart === null) {
            return ['ok' => false, 'error' => 'Cannot derive EXDATE for this event. Delete the whole series instead (use series_id).'];
        }
        $exDate = clone $dtStart;
        $exDate->name = 'EXDATE';
        $exDate->setDateTimes([$this->zonedOccurrence($dtStart, $occStart, $tz)], $dtStart->isFloating());
        $master->add($exDate);
        $this->removeOverride($v, $occurrenceTs, $tz);

        try {
            $this->backend->updateCalendarObject((int)$cal['id'], $uri, $v->serialize());
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Calendar update failed: ' . $e->getMessage()];
        }
        return ['ok' => true, 'result' => 'Deleted occurrence ' . $rawId . ' (rest of the series kept)'];
    }

    /** @return array{ok:true,result:array}|array{ok:false,error:string} */
    public function updateEvent(string $userId, array $args): array {
        $rawId = trim((string)($args['event_id'] ?? ''));
        if ($rawId === '') {
            return ['ok' => false, 'error' => 'event_id required (use the id from list_calendar_events)'];
        }
        [$id, $occurrenceTs] = $this->splitOccurrenceId($rawId);
        $scope = mb_strtolower(trim((string)($args['scope'] ?? '')));
        if ($scope === 'series') {
            $occurrenceTs = null;
        } elseif ($scope === 'occurrence' && $occurrenceTs === null) {
            return ['ok' => false, 'error' => 'Occurrence scope requires an occurrence id ("...#occ=...") as returned by list_calendar_events.'];
        }
        $parts = explode('/', $id, 2);
        $cal = $this->resolveCalendar($userId, $parts[0] ?? '');
        if ($cal === null) {
            return ['ok' => false, 'error' => 'Calendar not found'];
        }
        if (!$this->calendarWritable($cal, $userId)) {
            return ['ok' => false, 'error' => 'Calendar is read-only (shared or system). Only your own calendars can be modified.'];
        }
        $uri = $parts[1] ?? '';
        $raw = $this->backend->getCalendarObject((int)$cal['id'], $uri);
        if ($raw === null || !isset($raw['calendardata'])) {
            return ['ok' => false, 'error' => 'Event not found'];
        }
        try {
            $v = Reader::read((string)$raw['calendardata']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not parse event: ' . $e->getMessage()];
        }
        $master = $this->masterEvent($v);
        if ($master === null) {
            return ['ok' => false, 'error' => 'No VEVENT found'];
        }
        if ($occurrenceTs !== null && $this->isRecurringEvent($master)) {
            return $this->updateOccurrence($v, $master, $occurrenceTs, $args, $userId, $cal, $uri, $rawId);
        }
        $error = $this->applyEventFields($master, $args, $userId);
        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }
        if ($this->eventTimesChanged($args)) {
            $error = $this->validateEventRange($master, $userId);
            if ($error !== null) {
                return ['ok' => false, 'error' => $error];
            }
        }
        try {
            $this->backend->updateCalendarObject((int)$cal['id'], $uri, $v->serialize());
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Calendar update failed: ' . $e->getMessage()];
        }
        return ['ok' => true, 'result' => ['event' => ['id' => $rawId, 'title' => (string)$master->SUMMARY]]];
    }

    /** @return array{ok:true,result:string}|array{ok:false,error:string} */
    public function deleteEvent(string $userId, array $args): array {
        $rawId = trim((string)($args['event_id'] ?? ''));
        if ($rawId === '') {
            return ['ok' => false, 'error' => 'event_id required'];
        }
        [$id, $occurrenceTs] = $this->splitOccurrenceId($rawId);
        $scope = mb_strtolower(trim((string)($args['scope'] ?? '')));
        if ($scope === 'series') {
            $occurrenceTs = null;
        } elseif ($scope === 'occurrence' && $occurrenceTs === null) {
            return ['ok' => false, 'error' => 'Occurrence scope requires an occurrence id ("...#occ=...") as returned by list_calendar_events.'];
        }
        $parts = explode('/', $id, 2);
        $cal = $this->resolveCalendar($userId, $parts[0] ?? '');
        if ($cal === null) {
            return ['ok' => false, 'error' => 'Calendar not found'];
        }
        if (!$this->calendarWritable($cal, $userId)) {
            return ['ok' => false, 'error' => 'Calendar is read-only (shared or system). Only your own calendars can be modified.'];
        }
        $uri = $parts[1] ?? '';
        $raw = $this->backend->getCalendarObject((int)$cal['id'], $uri);
        if ($raw === null) {
            return ['ok' => false, 'error' => 'Event not found'];
        }
        if ($occurrenceTs !== null && isset($raw['calendardata'])) {
            try {
                $v = Reader::read((string)$raw['calendardata']);
            } catch (\Throwable $e) {
                $v = null;
            }
            $master = $v !== null ? $this->masterEvent($v) : null;
            if ($master !== null && $this->isRecurringEvent($master)) {
                return $this->deleteOccurrence($v, $master, $occurrenceTs, $userId, $cal, $uri, $rawId);
            }
        }
        try {
            $this->backend->deleteCalendarObject((int)$cal['id'], $uri);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Calendar delete failed: ' . $e->getMessage()];
        }
        return ['ok' => true, 'result' => 'Deleted event ' . $rawId];
    }

    /** @return array{ok:true,result:array}|array{ok:false,error:string} */
    public function listTasks(string $userId, array $args = []): array {
        $cals = $this->calendars($userId);
        if ($cals === []) {
            return ['ok' => false, 'error' => 'No calendar found for this user'];
        }
        // Status-Filter (Kommagetrennt oder Array; z.B. "needs-action,in-process").
        $statusFilter = [];
        if (isset($args['status'])) {
            $st = $args['status'];
            if (is_array($st)) {
                $statusFilter = array_map(static fn($s) => strtolower(trim((string)$s)), $st);
            } else {
                $statusFilter = array_filter(array_map(static fn($s) => strtolower(trim($s)), explode(',', (string)$st)));
            }
            $statusFilter = array_values(array_unique($statusFilter));
        }
        // Kategorie-Filter.
        $catFilter = [];
        if (isset($args['category'])) {
            $cats = $args['category'];
            if (is_array($cats)) {
                $catFilter = array_map(static fn($c) => strtolower(trim((string)$c)), $cats);
            } else {
                $catFilter = array_filter(array_map(static fn($c) => strtolower(trim($c)), explode(',', (string)$cats)));
            }
            $catFilter = array_values(array_unique($catFilter));
        }
        // Overdue-only: nur Aufgaben mit DUE < jetzt (in der Nutzer-Zeitzone).
        $overdueOnly = !empty($args['overdue_only']);
        $limit = max(1, min(self::MAX_TASK_RESULTS, (int)($args['limit'] ?? self::MAX_TASK_RESULTS)));
        $now = new \DateTimeImmutable('now', $this->userTimeZone($userId));
        $out = [];
        foreach ($cals as $c) {
            foreach ($this->backend->getCalendarObjects((int)$c['id']) as $obj) {
                if (count($out) >= $limit) {
                    break 2;
                }
                if (strtolower((string)($obj['component'] ?? '')) !== 'vtodo') {
                    continue;
                }
                $raw = $this->backend->getCalendarObject((int)$c['id'], (string)$obj['uri']);
                if (!isset($raw['calendardata'])) {
                    continue;
                }
                try {
                    $v = Reader::read((string)$raw['calendardata']);
                } catch (\Throwable $e) {
                    continue;
                }
                foreach ($v->VTODO as $vt) {
                    $status = strtolower((string)($vt->STATUS ?? ''));
                    if ($statusFilter !== [] && !in_array($status, $statusFilter, true)) {
                        continue;
                    }
                    if ($catFilter !== []) {
                        $catStr = strtolower((string)($vt->CATEGORIES ?? ''));
                        $catList = $catStr === '' ? [] : array_map('trim', explode(',', $catStr));
                        if (count(array_intersect($catFilter, $catList)) === 0) {
                            continue;
                        }
                    }
                    $due = $vt->DUE ? $vt->DUE->getDateTime() : null;
                    if ($overdueOnly && ($due === null || $due >= $now || $status === 'completed')) {
                        continue;
                    }
                    $out[] = [
                        'id' => $c['uri'] . '/' . $obj['uri'],
                        'calendar' => (string)$c['displayname'],
                        'title' => (string)($vt->SUMMARY ?? ''),
                        'status' => (string)($vt->STATUS ?? ''),
                        'due' => $due ? $due->format('Y-m-d\TH:i:s') : null,
                        'priority' => (int)(string)($vt->PRIORITY ?? 0),
                        'description' => (string)($vt->DESCRIPTION ?? ''),
                        'categories' => $vt->CATEGORIES ? array_map('trim', explode(',', (string)$vt->CATEGORIES)) : [],
                        'overdue' => $due !== null && $due < $now && $status !== 'completed',
                    ];
                    if (count($out) >= $limit) {
                        break 2;
                    }
                }
            }
        }
        $statuses = ['needs-action' => 0, 'in-process' => 1, 'completed' => 2, 'cancelled' => 3];
        usort($out, static function ($a, $b) use ($statuses) {
            $sa = $statuses[strtolower((string)$a['status'])] ?? 0;
            $sb = $statuses[strtolower((string)$b['status'])] ?? 0;
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            return (string)$a['due'] <=> (string)$b['due'];
        });
        return ['ok' => true, 'result' => ['tasks' => $out]];
    }

    /** @return array{ok:true,result:array}|array{ok:false,error:string} */
    public function createTask(string $userId, array $args): array {
        $title = trim((string)($args['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'Task title required'];
        }
        $cal = $this->resolveCalendar($userId, (string)($args['calendar'] ?? ''), true);
        if ($cal === null) {
            $cal = $this->resolveCalendar($userId, null, true);
        }
        if ($cal === null) {
            return ['ok' => false, 'error' => 'No writable calendar found. Create tasks only in your own calendars.'];
        }
        $allDay = false;
        $due = $this->parseTime((string)($args['due'] ?? ''), $userId, $allDay);
        $uid = 'ai-task-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
        $vc = new VCalendar();
        $vt = $vc->add('VTODO');
        $vt->add('UID', $uid);
        $vt->add('DTSTAMP', new \DateTimeImmutable('now'));
        $vt->add('SUMMARY', $title);
        $vt->add('STATUS', (string)($args['status'] ?? 'NEEDS-ACTION'));
        if ($due !== null) {
            if ($allDay) {
                $vt->add('DUE', $due->format('Ymd'));
            } else {
                $vt->add('DUE', $due->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'));
            }
        }
        if (($args['priority'] ?? 0) !== 0) {
            $vt->add('PRIORITY', (int)$args['priority']);
        }
        if (($args['description'] ?? '') !== '') {
            $vt->add('DESCRIPTION', (string)$args['description']);
        }
        if (($args['categories'] ?? '') !== '') {
            $vt->add('CATEGORIES', (string)$args['categories']);
        }
        try {
            $this->backend->createCalendarObject((int)$cal['id'], $uid . '.ics', $vc->serialize());
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Task write failed: ' . $e->getMessage()];
        }
        return ['ok' => true, 'result' => ['task' => ['id' => $cal['uri'] . '/' . $uid . '.ics', 'title' => $title, 'calendar' => (string)$cal['displayname']]]];
    }

    /** @return array{ok:true,result:array}|array{ok:false,error:string} */
    public function updateTask(string $userId, array $args): array {
        $id = trim((string)($args['task_id'] ?? ''));
        if ($id === '') {
            return ['ok' => false, 'error' => 'task_id required (use the id from list_tasks)'];
        }
        $parts = explode('/', $id, 2);
        $cal = $this->resolveCalendar($userId, $parts[0] ?? '');
        if ($cal === null) {
            return ['ok' => false, 'error' => 'Calendar not found'];
        }
        if (!$this->calendarWritable($cal, $userId)) {
            return ['ok' => false, 'error' => 'Calendar is read-only (shared or system). Only your own calendars can be modified.'];
        }
        $uri = $parts[1] ?? '';
        $raw = $this->backend->getCalendarObject((int)$cal['id'], $uri);
        if ($raw === null || !isset($raw['calendardata'])) {
            return ['ok' => false, 'error' => 'Task not found'];
        }
        try {
            $v = Reader::read((string)$raw['calendardata']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not parse task: ' . $e->getMessage()];
        }
        $vt = $v->VTODO ? $v->VTODO[0] : null;
        if ($vt === null) {
            return ['ok' => false, 'error' => 'No VTODO found'];
        }
        if (isset($args['title']) && (string)$args['title'] !== '') {
            $vt->SUMMARY = (string)$args['title'];
        }
        if (array_key_exists('status', $args)) {
            $status = strtoupper((string)$args['status']);
            $allowed = ['NEEDS-ACTION', 'IN-PROCESS', 'COMPLETED', 'CANCELLED'];
            if (in_array($status, $allowed, true)) {
                $vt->STATUS = $status;
                if ($status === 'COMPLETED') {
                    $vt->{'PERCENT-COMPLETE'} = 100;
                }
            }
        }
        if (array_key_exists('due', $args)) {
            $vt->remove('DUE');
            if (trim((string)$args['due']) !== '') {
                $allDay = false;
                $due = $this->parseTime((string)$args['due'], $userId, $allDay);
                if ($due !== null) {
                    $vt->add('DUE', $allDay ? $due->format('Ymd') : $due->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'));
                }
            }
        }
        if (array_key_exists('description', $args)) {
            if ((string)$args['description'] === '') {
                unset($vt->DESCRIPTION);
            } else {
                $vt->DESCRIPTION = (string)$args['description'];
            }
        }
        if (array_key_exists('categories', $args)) {
            if (trim((string)$args['categories']) === '') {
                unset($vt->CATEGORIES);
            } else {
                $vt->CATEGORIES = (string)$args['categories'];
            }
        }
        if (array_key_exists('priority', $args)) {
            $prio = max(0, min(9, (int)$args['priority']));
            if ($prio === 0) {
                unset($vt->PRIORITY);
            } else {
                $vt->PRIORITY = $prio;
            }
        }
        try {
            $this->backend->updateCalendarObject((int)$cal['id'], $uri, $v->serialize());
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Task update failed: ' . $e->getMessage()];
        }
        return ['ok' => true, 'result' => ['task' => ['id' => $id, 'title' => (string)$vt->SUMMARY, 'status' => (string)($vt->STATUS ?? '')]]];
    }

    /** @return array{ok:true,result:string}|array{ok:false,error:string} */
    public function deleteTask(string $userId, array $args): array {
        $id = trim((string)($args['task_id'] ?? ''));
        if ($id === '') {
            return ['ok' => false, 'error' => 'task_id required'];
        }
        $parts = explode('/', $id, 2);
        $cal = $this->resolveCalendar($userId, $parts[0] ?? '');
        if ($cal === null) {
            return ['ok' => false, 'error' => 'Calendar not found'];
        }
        if (!$this->calendarWritable($cal, $userId)) {
            return ['ok' => false, 'error' => 'Calendar is read-only (shared or system). Only your own calendars can be modified.'];
        }
        $uri = $parts[1] ?? '';
        $raw = $this->backend->getCalendarObject((int)$cal['id'], $uri);
        if ($raw === null) {
            return ['ok' => false, 'error' => 'Task not found'];
        }
        try {
            $this->backend->deleteCalendarObject((int)$cal['id'], $uri);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Task delete failed: ' . $e->getMessage()];
        }
        return ['ok' => true, 'result' => 'Deleted task ' . $id];
    }

    /** @return array{ok:true,result:array}|array{ok:false,error:string} */
    public function completeTask(string $userId, array $args): array {
        return $this->updateTask($userId, array_merge($args, ['status' => 'COMPLETED']));
    }

    /**
     * Findet freie Zeitfenster (Slots) im Kalender des Nutzers.
     * Parameter: days (1-30), min_minutes (default 30), workday_start/end "HH:MM".
     * Liefert die ersten N Lücken >= min_minutes innerhalb der täglichen Arbeitszeit.
     * @return array{ok:true,result:array}|array{ok:false,error:string}
     */
    public function findFreeSlots(string $userId, array $args = []): array {
        $days = isset($args['days']) ? max(1, min(30, (int)$args['days'])) : 7;
        $minMinutes = isset($args['min_minutes']) ? max(5, min(480, (int)$args['min_minutes'])) : 30;
        $tz = $this->userTimeZone($userId);
        $today = new \DateTimeImmutable('today', $tz);
        // 09:00–18:00 default work hours.
        $workStart = $this->parseHHMM((string)($args['workday_start'] ?? '09:00'));
        $workEnd = $this->parseHHMM((string)($args['workday_end'] ?? '18:00'));
        if ($workStart === null) { $workStart = [9, 0]; }
        if ($workEnd === null || $workEnd <= $workStart) { $workEnd = [18, 0]; }
        $cal = $this->resolveCalendar($userId, (string)($args['calendar'] ?? ''));
        $cals = $cal !== null ? [$cal] : $this->calendars($userId);
        if ($cals === []) {
            return ['ok' => false, 'error' => 'No calendar found for this user'];
        }
        // Sammle alle VEvents im Zeitraum.
        $rangeStart = $today;
        $rangeEnd = $today->modify('+' . $days . ' days');
        $busy = [];
        foreach ($cals as $c) {
            foreach ($this->eventUrisInRange((int)$c['id'], $rangeStart, $rangeEnd) as $uri) {
                $raw = $this->backend->getCalendarObject((int)$c['id'], $uri);
                if (!isset($raw['calendardata'])) { continue; }
                try {
                    $v = Reader::read((string)$raw['calendardata']);
                } catch (\Throwable $e) { continue; }
                foreach ($this->expandEvents($v, $rangeStart, $rangeEnd, $userId) as $occurrence) {
                    $ve = $occurrence['event'];
                    $dtstart = $occurrence['start'];
                    $dtend = $occurrence['end'] ?? $dtstart->modify('+1 hour');
                    if ($occurrence['all_day']) {
                        // Ganztages-Termine blockieren den ganzen Tag.
                        $busy[] = [
                            (new \DateTimeImmutable($dtstart->format('Y-m-d') . ' 00:00:00', $tz))->getTimestamp(),
                            (new \DateTimeImmutable($dtstart->format('Y-m-d') . ' 23:59:59', $tz))->getTimestamp(),
                        ];
                    } else {
                        $busy[] = [
                            $dtstart->setTimezone($tz)->getTimestamp(),
                            $dtend->setTimezone($tz)->getTimestamp(),
                        ];
                    }
                }
            }
        }
        // Suche Slot je Tag im Arbeitsfenster.
        $slots = [];
        for ($d = 0; $d < $days && count($slots) < 10; $d++) {
            $day = $today->modify('+' . $d . ' days');
            $winStart = $day->setTime($workStart[0], $workStart[1]);
            $winEnd = $day->setTime($workEnd[0], $workEnd[1]);
            $cursor = $winStart->getTimestamp();
            $winEndTs = $winEnd->getTimestamp();
            // Sortiere busy nach start.
            $dayBusy = array_filter($busy, static function ($b) use ($winStart, $winEnd) {
                return $b[1] > $winStart->getTimestamp() && $b[0] < $winEnd->getTimestamp();
            });
            usort($dayBusy, static fn($a, $b) => $a[0] <=> $b[0]);
            foreach ($dayBusy as [$bs, $be]) {
                if ($bs > $cursor && ($bs - $cursor) >= $minMinutes * 60) {
                    $slots[] = [
                        'start' => date('Y-m-d\TH:i:s', $cursor),
                        'end' => date('Y-m-d\TH:i:s', $bs),
                        'minutes' => (int)(($bs - $cursor) / 60),
                        'day' => $day->format('Y-m-d'),
                    ];
                    if (count($slots) >= 10) { break 2; }
                }
                $cursor = max($cursor, $be);
                if ($cursor >= $winEndTs) { break; }
            }
            if ($cursor < $winEndTs && ($winEndTs - $cursor) >= $minMinutes * 60) {
                $slots[] = [
                    'start' => date('Y-m-d\TH:i:s', $cursor),
                    'end' => date('Y-m-d\TH:i:s', $winEndTs),
                    'minutes' => (int)(($winEndTs - $cursor) / 60),
                    'day' => $day->format('Y-m-d'),
                ];
            }
        }
        return ['ok' => true, 'result' => ['slots' => $slots, 'count' => count($slots)]];
    }

    /** @return array{0:int,1:int}|null */
    private function parseHHMM(string $val): ?array {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($val), $m)) {
            $h = max(0, min(23, (int)$m[1]));
            $mi = max(0, min(59, (int)$m[2]));
            return [$h, $mi];
        }
        return null;
    }
}
