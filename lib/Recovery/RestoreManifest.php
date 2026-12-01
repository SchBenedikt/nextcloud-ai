<?php

declare(strict_types=1);

namespace OCA\EvaAi\Recovery;

/**
 * Restore-point manifest for the backup/restore rehearsal (issue #977).
 *
 * The manifest is a small JSON document produced next to a consistent backup
 * set. It records when the SQL dump and the AppData archive were taken so a
 * restore can prove both artifacts describe the same recovery point. It also
 * carries the egress flags that must still be disabled after the restore and
 * optional expected row counts for post-restore integrity checks.
 *
 * This class is deliberately free of Nextcloud/OCP dependencies so the
 * validation logic stays unit-testable; the runtime rehearsal script
 * (tests/runtime/restore-rehearsal.php) is the only consumer that touches
 * OCP services.
 */
final class RestoreManifest {
    public const FORMAT = 'eva-ai.restore-manifest/1';
    public const DEFAULT_TOLERANCE_SECONDS = 300;
    public const MAX_TOLERANCE_SECONDS = 86400;

    /** Database backends a rehearsal may target. */
    private const BACKENDS = ['sqlite', 'mysql', 'mariadb', 'pgsql', 'postgresql'];

    /** Optional expected-count keys the runtime script knows how to verify. */
    private const EXPECTED_KEYS = ['documents', 'chunks', 'sql_chats', 'encrypted_chats'];

    /** Egress switches that must stay disabled until an operator approves. */
    private const DEFAULT_DISABLED_CONFIG = [
        'qdrant_enabled',
        'vector_sync_enabled',
        'vector_points_enabled',
    ];

    /**
     * @param array<string,string> $requiredDisabledConfig appconfig keys that
     *        must not be '1' after the restore.
     * @param array<string,int>    $expectedCounts       optional row counts the
     *        restored database is expected to contain.
     */
    private function __construct(
        public readonly string $databaseBackend,
        public readonly int $sqlDumpTakenAt,
        public readonly int $appDataTakenAt,
        public readonly int $toleranceSeconds,
        public readonly array $requiredDisabledConfig,
        public readonly array $expectedCounts,
        public readonly ?string $label,
    ) {
    }

    public static function fromFile(string $path): self {
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException('Restore manifest is not a readable file: ' . $path);
        }
        $json = file_get_contents($path);
        if ($json === false) {
            throw new \InvalidArgumentException('Restore manifest could not be read: ' . $path);
        }
        return self::fromJson($json);
    }

    public static function fromJson(string $json): self {
        $data = json_decode($json, true);
        if (!is_array($data) || array_is_list($data)) {
            throw new \InvalidArgumentException('Restore manifest must be a JSON object.');
        }
        $format = $data['format'] ?? null;
        if (!is_string($format) || $format !== self::FORMAT) {
            throw new \InvalidArgumentException('Restore manifest format must be "' . self::FORMAT . '".');
        }
        $backend = $data['database_backend'] ?? null;
        if (!is_string($backend) || !in_array(strtolower($backend), self::BACKENDS, true)) {
            throw new \InvalidArgumentException('Restore manifest database_backend must be one of: ' . implode(', ', self::BACKENDS) . '.');
        }
        $sqlDump = self::timestamp($data['sql_dump_taken_at'] ?? null, 'sql_dump_taken_at');
        $appData = self::timestamp($data['appdata_archive_taken_at'] ?? null, 'appdata_archive_taken_at');
        $tolerance = self::DEFAULT_TOLERANCE_SECONDS;
        if (array_key_exists('tolerance_seconds', $data)) {
            $raw = $data['tolerance_seconds'];
            if (!is_int($raw) || $raw < 0 || $raw > self::MAX_TOLERANCE_SECONDS) {
                throw new \InvalidArgumentException('Restore manifest tolerance_seconds must be an integer between 0 and ' . self::MAX_TOLERANCE_SECONDS . '.');
            }
            $tolerance = $raw;
        }
        $disabled = self::DEFAULT_DISABLED_CONFIG;
        if (array_key_exists('required_disabled_config', $data)) {
            $raw = $data['required_disabled_config'];
            if (!is_array($raw) || !array_is_list($raw)) {
                throw new \InvalidArgumentException('Restore manifest required_disabled_config must be a list of appconfig keys.');
            }
            $disabled = [];
            foreach ($raw as $key) {
                if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) !== 1) {
                    throw new \InvalidArgumentException('Restore manifest required_disabled_config contains an invalid appconfig key.');
                }
                $disabled[] = $key;
            }
            $disabled = array_values(array_unique($disabled));
        }
        $expected = [];
        if (array_key_exists('expected', $data)) {
            $raw = $data['expected'];
            if (!is_array($raw) || array_is_list($raw)) {
                throw new \InvalidArgumentException('Restore manifest expected must be an object of row counts.');
            }
            foreach ($raw as $key => $value) {
                if (!in_array($key, self::EXPECTED_KEYS, true) || !is_int($value) || $value < 0) {
                    throw new \InvalidArgumentException('Restore manifest expected contains an unsupported key or count.');
                }
                $expected[$key] = $value;
            }
        }
        $label = null;
        if (array_key_exists('label', $data)) {
            $raw = $data['label'];
            if (!is_string($raw) || strlen($raw) > 200) {
                throw new \InvalidArgumentException('Restore manifest label must be a string of at most 200 characters.');
            }
            $label = $raw === '' ? null : $raw;
        }
        return new self(strtolower($backend), $sqlDump, $appData, $tolerance, $disabled, $expected, $label);
    }

    private static function timestamp(mixed $value, string $field): int {
        // Accept Unix seconds as an integer or a numeric string; reject floats
        // and out-of-range values so a malformed manifest cannot pass silently.
        if (is_string($value) && preg_match('/^[0-9]{1,12}$/D', $value) === 1) {
            $value = (int)$value;
        }
        if (!is_int($value) || $value <= 0 || $value > 4102444800) { // 2100-01-01
            throw new \InvalidArgumentException('Restore manifest ' . $field . ' must be a Unix timestamp.');
        }
        return $value;
    }

    /** Absolute difference between the two artifact timestamps, in seconds. */
    public function driftSeconds(): int {
        return abs($this->sqlDumpTakenAt - $this->appDataTakenAt);
    }

    /**
     * True when both artifacts were taken within the declared tolerance of
     * each other, i.e. they describe one recovery point. A mismatch means a
     * mismatched recovery point: restore must not proceed.
     */
    public function isConsistent(): bool {
        return $this->driftSeconds() <= $this->toleranceSeconds;
    }

    /** Human-readable summary for rehearsal records; contains no secrets. */
    public function describe(): string {
        return sprintf(
            'backend=%s sql_dump_at=%d appdata_at=%d drift=%ds tolerance=%ds label=%s',
            $this->databaseBackend,
            $this->sqlDumpTakenAt,
            $this->appDataTakenAt,
            $this->driftSeconds(),
            $this->toleranceSeconds,
            $this->label ?? '-',
        );
    }
}
