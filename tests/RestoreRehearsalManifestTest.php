<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Recovery\RestoreManifest;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for the restore-manifest validation used by the
 * backup/restore rehearsal (issue #977): a mismatched recovery point must be
 * rejected before any post-restore check runs.
 */
final class RestoreRehearsalManifestTest extends TestCase {
    private function validJson(array $overrides = []): string {
        return json_encode(array_merge([
            'format' => RestoreManifest::FORMAT,
            'database_backend' => 'sqlite',
            'sql_dump_taken_at' => 1767225600,
            'appdata_archive_taken_at' => 1767225600,
            'label' => 'staging rehearsal',
        ], $overrides), JSON_THROW_ON_ERROR);
    }

    public function testValidManifestParsesAndIsConsistent(): void {
        $manifest = RestoreManifest::fromJson($this->validJson([
            'appdata_archive_taken_at' => 1767225600 + 120,
        ]));
        self::assertSame('sqlite', $manifest->databaseBackend);
        self::assertSame(120, $manifest->driftSeconds());
        self::assertTrue($manifest->isConsistent());
        self::assertContains('qdrant_enabled', $manifest->requiredDisabledConfig);
    }

    public function testMismatchedRecoveryPointIsInconsistent(): void {
        $manifest = RestoreManifest::fromJson($this->validJson([
            'sql_dump_taken_at' => 1767225600,
            'appdata_archive_taken_at' => 1767225600 + RestoreManifest::DEFAULT_TOLERANCE_SECONDS + 1,
        ]));
        self::assertFalse($manifest->isConsistent());
        self::assertSame(RestoreManifest::DEFAULT_TOLERANCE_SECONDS + 1, $manifest->driftSeconds());
    }

    public function testToleranceBoundaryIsInclusive(): void {
        $manifest = RestoreManifest::fromJson($this->validJson([
            'tolerance_seconds' => 60,
            'appdata_archive_taken_at' => 1767225600 + 60,
        ]));
        self::assertTrue($manifest->isConsistent());
    }

    public function testAllDocumentedBackendsAreAccepted(): void {
        foreach (['sqlite', 'mysql', 'mariadb', 'pgsql', 'postgresql'] as $backend) {
            $manifest = RestoreManifest::fromJson($this->validJson(['database_backend' => $backend]));
            self::assertSame(strtolower($backend), $manifest->databaseBackend);
        }
    }

    public function testMissingFormatIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        RestoreManifest::fromJson(json_encode(['database_backend' => 'sqlite'], JSON_THROW_ON_ERROR));
    }

    public function testUnknownBackendIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        RestoreManifest::fromJson($this->validJson(['database_backend' => 'oracle']));
    }

    public function testInvalidTimestampIsRejected(): void {
        $rejected = 0;
        foreach ([0, -5, 'not-a-time', 1.5, null] as $bad) {
            try {
                RestoreManifest::fromJson($this->validJson(['sql_dump_taken_at' => $bad]));
                self::fail('Timestamp ' . var_export($bad, true) . ' must be rejected.');
            } catch (\InvalidArgumentException) {
                $rejected++;
            }
        }
        self::assertSame(5, $rejected);
    }

    public function testExpectedCountsValidateKeysAndValues(): void {
        $manifest = RestoreManifest::fromJson($this->validJson([
            'expected' => ['documents' => 3, 'chunks' => 12, 'sql_chats' => 1, 'encrypted_chats' => 1],
        ]));
        self::assertSame(3, $manifest->expectedCounts['documents']);
        self::assertSame(12, $manifest->expectedCounts['chunks']);

        $this->expectException(\InvalidArgumentException::class);
        RestoreManifest::fromJson($this->validJson(['expected' => ['vectors' => 4]]));
    }

    public function testRequiredDisabledConfigValidatesKeys(): void {
        RestoreManifest::fromJson($this->validJson([
            'required_disabled_config' => ['qdrant_enabled', 'web_search_enabled'],
        ]));
        $this->expectException(\InvalidArgumentException::class);
        RestoreManifest::fromJson($this->validJson([
            'required_disabled_config' => ['qdrant_enabled', 'DROP TABLE users;--'],
        ]));
    }

    public function testFromFileRejectsMissingFile(): void {
        $this->expectException(\InvalidArgumentException::class);
        RestoreManifest::fromFile('/nonexistent/restore-manifest.json');
    }

    public function testDescribeContainsNoSecrets(): void {
        $manifest = RestoreManifest::fromJson($this->validJson());
        $description = $manifest->describe();
        self::assertStringContainsString('backend=sqlite', $description);
        self::assertStringNotContainsString('password', $description);
    }
}
