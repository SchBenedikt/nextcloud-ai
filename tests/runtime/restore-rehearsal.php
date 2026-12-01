<?php

declare(strict_types=1);

// Opt-in post-restore rehearsal check: verifies a restored instance against a
// backup-set manifest and confirms outbound provider/vector egress is still
// disabled. Read-only with respect to app data; performs no provider calls.
if (PHP_SAPI !== 'cli' || getenv('EVA_TEST_RESTORE_REHEARSAL') !== '1') {
    throw new RuntimeException('CLI only; explicitly set EVA_TEST_RESTORE_REHEARSAL=1.');
}
$root = getenv('NEXTCLOUD_ROOT');
$manifestPath = getenv('EVA_TEST_RESTORE_MANIFEST');
$uid = getenv('EVA_TEST_RESTORE_USER');
if (!$root || !is_file($root . '/occ') || !$manifestPath || !is_file($manifestPath)
    || !$uid || !str_starts_with($uid, 'eva-runtime-audit-')) {
    throw new RuntimeException('Set NEXTCLOUD_ROOT, EVA_TEST_RESTORE_MANIFEST and a disposable EVA_TEST_RESTORE_USER (eva-runtime-audit-*).');
}

// The manifest check runs before Nextcloud boots, so the app autoloader is
// not registered yet; load the repository Composer autoloader explicitly.
if (!class_exists(\OCA\EvaAi\Recovery\RestoreManifest::class)) {
    $loader = dirname(__DIR__, 2) . '/vendor/autoload.php';
    if (is_file($loader)) {
        $composer = require $loader;
        $composer->addPsr4('OCA\\EvaAi\\', dirname(__DIR__, 2) . '/lib/', true);
        $composer->register(true);
    }
}

use OCA\EvaAi\Db\{AccountCleanupRepository, ChunkMapper, DocumentMapper, EncryptedChatRepository, VectorGenerationRepository, VectorOutboxRepository};
use OCA\EvaAi\Recovery\RestoreManifest;
use OCA\EvaAi\Service\{AppConfig, ChatStore, DirtyIndexStore};
use OCA\EvaAi\Vector\VectorStorageStatus;

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    // No frame arguments: those may contain credentials or message contents.
    foreach ($error->getTrace() as $frame) {
        fwrite(STDERR, ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '')
            . ' at ' . ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? 0) . PHP_EOL);
    }
    exit(1);
});

$hrtime = static fn(): float => hrtime(true) / 1e9;
$startedAt = $hrtime();

// --- Phase 1: manifest validation (pre-restore gate) -------------------------
$manifestStart = $hrtime();
$manifest = RestoreManifest::fromFile($manifestPath);
$manifestSeconds = $hrtime() - $manifestStart;
echo 'INFO: manifest ' . $manifest->describe() . PHP_EOL;
echo sprintf('INFO: manifest validation took %.3fs', $manifestSeconds) . PHP_EOL;
if (!$manifest->isConsistent()) {
    // Mismatched recovery point: the SQL dump and AppData archive do not
    // describe the same instant. Fail loudly before touching the database.
    fwrite(STDERR, sprintf(
        'FAIL: mismatched recovery point: SQL dump and AppData archive differ by %ds, exceeding tolerance %ds. Restore aborted.',
        $manifest->driftSeconds(),
        $manifest->toleranceSeconds,
    ) . PHP_EOL);
    exit(1);
}
echo 'PASS: SQL dump and AppData archive describe one recovery point.' . PHP_EOL;

// --- Phase 2: boot Nextcloud on the restored instance ------------------------
define('OC_CONSOLE', 1);
$_SERVER['SCRIPT_FILENAME'] = $root . '/occ';
$_SERVER['SCRIPT_NAME'] = '/occ';
chdir($root);
require $root . '/lib/base.php';

$user = OC::$server->get(OCP\IUserManager::class)->get($uid);
if ($user === null) {
    fwrite(STDERR, 'FAIL: disposable audit account ' . $uid . ' does not exist on the restored instance.' . PHP_EOL);
    exit(1);
}

$failures = 0;
$checks = 0;
$report = static function (string $name, callable $check) use (&$failures, &$checks): void {
    $checks++;
    try {
        $detail = $check();
        echo 'PASS: ' . $name . ($detail !== '' ? ' (' . $detail . ')' : '') . PHP_EOL;
    } catch (Throwable $error) {
        $failures++;
        // Report the exception class and message only; no stack arguments.
        echo 'FAIL: ' . $name . ' (' . get_class($error) . ': ' . $error->getMessage() . ')' . PHP_EOL;
    }
};
$countOf = static function (array $items): int { return count($items); };

$verifyStart = $hrtime();

// --- Phase 3: post-restore integrity checks ----------------------------------
$chats = null;
$report('chat store list is readable for the audit account', static function () use ($uid, &$chats): string {
    $chats = OC::$server->get(ChatStore::class)->list($uid);
    return 'chats=' . count($chats);
});

$report('encrypted chat repository is readable', static function () use ($uid, $manifest): string {
    $encrypted = OC::$server->get(EncryptedChatRepository::class);
    $count = $encrypted->chatCount($uid);
    $migration = $encrypted->migrationState($uid);
    $sqlReads = $encrypted->sqlReadsEnabled($uid);
    $expected = $manifest->expectedCounts['encrypted_chats'] ?? null;
    if ($expected !== null && $count !== $expected) {
        throw new RuntimeException('encrypted chat count ' . $count . ' != expected ' . $expected);
    }
    return 'encrypted_chats=' . $count . ' migration=' . ($migration['state'] ?? 'none')
        . ' sql_reads=' . ($sqlReads ? 'on' : 'off');
});

$documents = OC::$server->get(DocumentMapper::class);
$chunks = OC::$server->get(ChunkMapper::class);
$generations = OC::$server->get(VectorGenerationRepository::class);

$report('indexed document count matches the backup manifest', static function () use ($documents, $uid, $manifest): string {
    $count = $documents->countForUser($uid);
    $expected = $manifest->expectedCounts['documents'] ?? null;
    if ($expected !== null && $count !== $expected) {
        throw new RuntimeException('documents ' . $count . ' != expected ' . $expected);
    }
    return 'documents=' . $count . ($expected !== null ? ' (expected ' . $expected . ')' : ' (no expectation recorded)');
});

$report('indexed chunk count matches the backup manifest', static function () use ($chunks, $uid, $manifest): string {
    $count = $chunks->countForUser($uid);
    $expected = $manifest->expectedCounts['chunks'] ?? null;
    if ($expected !== null && $count !== $expected) {
        throw new RuntimeException('chunks ' . $count . ' != expected ' . $expected);
    }
    return 'chunks=' . $count . ($expected !== null ? ' (expected ' . $expected . ')' : ' (no expectation recorded)');
});

$report('chat count matches the backup manifest', static function () use (&$chats, $manifest): string {
    $count = $countOf($chats ?? []);
    $expected = $manifest->expectedCounts['sql_chats'] ?? null;
    if ($expected !== null && $count !== $expected) {
        throw new RuntimeException('sql chats ' . $count . ' != expected ' . $expected);
    }
    return 'sql_chats=' . $count . ($expected !== null ? ' (expected ' . $expected . ')' : ' (no expectation recorded)');
});

$report('vector generation state is intact and not erasure-blocked', static function () use ($generations, $uid): string {
    $backend = $generations->retrievalBackendForUser($uid);
    $owner = $generations->ownerStatus($uid);
    if ($owner === 'blocked') {
        throw new RuntimeException('restored account still carries the erasure fence');
    }
    $active = $generations->activeGenerationForUser($uid);
    return 'retrieval_backend=' . $backend . ' owner=' . $owner
        . ' active_generation=' . ($active === null ? 'none' : $active->id);
});

$report('vector outbox and account-cleanup backlog are readable', static function () use ($uid): string {
    $outbox = OC::$server->get(VectorOutboxRepository::class);
    $queue = ['pending' => 0, 'processing' => 0, 'dead' => 0];
    foreach ($outbox->stats(true) as $row) {
        $state = (string)$row['state'];
        if (array_key_exists($state, $queue)) $queue[$state] = (int)$row['events'];
    }
    $cleanup = OC::$server->get(AccountCleanupRepository::class)->summary(time());
    $dirty = OC::$server->get(DirtyIndexStore::class)->pending($uid);
    return 'outbox=' . json_encode($queue) . ' cleanup_pending=' . $cleanup['pending']
        . ' dirty_pending=' . $dirty . ' cleanup_oldest_s=' . $cleanup['oldest'];
});

$report('vector storage status snapshot is available', static function (): string {
    $status = OC::$server->get(VectorStorageStatus::class)->snapshot();
    if (($status['available'] ?? false) !== true) {
        throw new RuntimeException('vector storage status reports unavailable');
    }
    return 'retrieval_backend=' . ($status['retrieval_backend'] ?? 'unknown');
});

// --- Phase 4: outbound egress must stay disabled ------------------------------
$config = OC::$server->get(OCP\IConfig::class);
$report('outbound provider and vector egress stays disabled', static function () use ($config, $manifest): string {
    $enabled = [];
    foreach ($manifest->requiredDisabledConfig as $key) {
        if ($config->getAppValue(AppConfig::APP, $key, '0') === '1') {
            $enabled[] = $key;
        }
    }
    if ($enabled !== []) {
        throw new RuntimeException('egress flags still enabled after restore: ' . implode(', ', $enabled));
    }
    return 'verified_disabled=' . count($manifest->requiredDisabledConfig) . ' flags';
});

$verifySeconds = $hrtime() - $verifyStart;
$totalSeconds = $hrtime() - $startedAt;

// Report provider/Qdrant endpoint configuration presence without exposing
// credentials: only whether a target is configured, never the URL or key.
$status = OC::$server->get(\OCA\EvaAi\Vector\QdrantConnection::class)->status();
echo 'INFO: qdrant configured=' . ($status['configured'] ? 'yes' : 'no')
    . ' enabled=' . ($status['enabled'] ? 'yes' : 'no') . PHP_EOL;

echo sprintf('INFO: post-restore verification took %.3fs across %d checks', $verifySeconds, $checks) . PHP_EOL;
echo sprintf('INFO: total rehearsal check took %.3fs', $totalSeconds) . PHP_EOL;

if ($failures > 0) {
    fwrite(STDERR, sprintf('FAIL: restore rehearsal finished with %d of %d checks failing.', $failures, $checks) . PHP_EOL);
    exit(1);
}
echo 'PASS: restore rehearsal completed; record durations and backlog figures in the rehearsal log (docs/RECOVERY.md).' . PHP_EOL;
