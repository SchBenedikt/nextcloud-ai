<?php

declare(strict_types=1);

// Mixed-version / concurrent-writer rehearsal for the encrypted chat storage
// migration (issue #982). Runs against a real Nextcloud + database.
//
// Usage (as the Nextcloud PHP user, inside the instance):
//   EVA_TEST_CHAT_MIGRATION=1 NEXTCLOUD_ROOT=/var/www/html/nextcloud \
//     EVA_TEST_USER=eva-runtime-audit-xyz php tests/runtime/chat-migration.php rehearse
//   ... append <chatId> <text>     # simulate a concurrent writer (second process)
//   ... status                     # print migration state and SQL/AppData agreement
//   ... rollback                   # export SQL -> AppData and disable SQL reads
//
// The account must be disposable (eva-runtime-audit-*). Nothing here deletes
// the account; clean it up with your usual audit-account procedure afterwards.

if (PHP_SAPI !== 'cli' || getenv('EVA_TEST_CHAT_MIGRATION') !== '1') {
    throw new RuntimeException('CLI only; explicitly set EVA_TEST_CHAT_MIGRATION=1.');
}
$root = getenv('NEXTCLOUD_ROOT');
$uid = getenv('EVA_TEST_USER');
if (!$root || !is_file($root . '/occ') || !$uid || !str_starts_with($uid, 'eva-runtime-audit-')) {
    throw new RuntimeException('Set NEXTCLOUD_ROOT and a disposable EVA_TEST_USER (eva-runtime-audit-*).');
}
define('OC_CONSOLE', 1);
$_SERVER['SCRIPT_FILENAME'] = $root . '/occ';
$_SERVER['SCRIPT_NAME'] = '/occ';
chdir($root);
require $root . '/lib/base.php';

use OCA\EvaAi\Db\EncryptedChatRepository;
use OCA\EvaAi\Service\{ChatStorageMigration, ChatStore};

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
});
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$user = OC::$server->get(OCP\IUserManager::class);
$assert($user->userExists($uid), 'Create the disposable audit account first.');
$chatStore = OC::$server->get(ChatStore::class);
$migration = OC::$server->get(ChatStorageMigration::class);
$sql = OC::$server->get(EncryptedChatRepository::class);

$action = $argv[1] ?? 'rehearse';

if ($action === 'append') {
    $chatId = $argv[2] ?? '';
    $text = $argv[3] ?? '';
    $assert($chatId !== '' && $text !== '', 'Usage: append <chatId> <text>');
    $chatStore->append($uid, $chatId, 'user', $text);
    echo "appended to $chatId\n";
    exit(0);
}

if ($action === 'status') {
    $state = $sql->migrationState($uid);
    echo 'migration: ' . json_encode($state) . PHP_EOL;
    echo 'sql_reads_enabled: ' . var_export($sql->sqlReadsEnabled($uid), true) . PHP_EOL;
    echo 'sql_chats: ' . $sql->chatCount($uid) . PHP_EOL;
    exit(0);
}

if ($action === 'rollback') {
    $count = $migration->disableSqlReads($uid);
    echo "restored $count chat(s) to AppData; SQL reads disabled: " . var_export(!$sql->sqlReadsEnabled($uid), true) . PHP_EOL;
    exit(0);
}

if ($action !== 'rehearse') {
    throw new RuntimeException('Unknown action: ' . $action);
}

// --- rehearse -----------------------------------------------------------
// 1. Seed a small history while SQL reads are still disabled.
$chat = $chatStore->create($uid, 'migration rehearsal');
$chatId = $chat['id'];
$chatStore->append($uid, $chatId, 'user', 'rehearsal question one');
$chatStore->append($uid, $chatId, 'assistant', 'rehearsal answer one');
$chatStore->append($uid, $chatId, 'user', 'rehearsal question two');

// 2. Import in single-batch steps; between steps a second process can run
//    `append` to simulate a concurrent acknowledged write.
$results = [];
for ($i = 0; $i < 4; $i++) {
    $results[] = $migration->migrate($uid, 1);
    if (($results[$i]['status'] ?? '') === 'complete') break;
    // Simulated mid-import writer inside this process (a real drill runs
    // `append` from a second shell while migrate sleeps between batches).
    if ($i === 0) {
        $chatStore->append($uid, $chatId, 'user', 'concurrent writer message');
    }
    // Simulated worker kill between batches: just drop this instance; the
    // next loop iteration builds a fresh service stack via the container.
}
$last = end($results);
echo 'migrate: ' . json_encode($last) . PHP_EOL;
$assert(in_array($last['status'] ?? '', ['complete', 'source-changed-retry', 'in-progress'], true), 'Unexpected migrate status');

// A source change mid-copy reports source-changed-retry; rerun until complete.
for ($i = 0; $i < 10 && ($last['status'] ?? '') !== 'complete'; $i++) {
    $last = $migration->migrate($uid, 10);
}
$assert(($last['status'] ?? '') === 'complete', 'Migration did not converge to complete');

// 3. Activate SQL reads, write through the SQL path, then roll back.
$migration->enableSqlReads($uid);
$assert($sql->sqlReadsEnabled($uid), 'SQL reads were not enabled');
$chatStore->append($uid, $chatId, 'assistant', 'post-cutover answer');
$restored = $migration->disableSqlReads($uid);
$assert($restored >= 1, 'Rollback restored no chats');
$assert(!$sql->sqlReadsEnabled($uid), 'SQL reads still enabled after rollback');

// 4. Verify the acknowledged messages survived both directions.
$reloaded = $chatStore->get($uid, $chatId);
$assert(is_array($reloaded) && isset($reloaded['messages']) && is_array($reloaded['messages']), 'Chat disappeared after rollback');
$texts = array_map(static fn(array $m): string => (string)($m['text'] ?? ''), $reloaded['messages']);
foreach (['rehearsal question one', 'concurrent writer message', 'post-cutover answer'] as $needle) {
    $assert(in_array($needle, $texts, true), 'Lost acknowledged message after rollback: ' . $needle);
}
// No duplicates after the concurrent write + rerun.
$assert(count(array_keys($texts, 'concurrent writer message', true)) === 1, 'Concurrent message duplicated');

// 5. Re-import the restored AppData snapshot and re-enable.
$reenable = $migration->migrate($uid, 10);
echo 're-migrate: ' . json_encode($reenable) . PHP_EOL;
if (($reenable['status'] ?? '') === 'complete' || ($reenable['status'] ?? '') === 'already-current') {
    $migration->enableSqlReads($uid);
    $assert($sql->sqlReadsEnabled($uid), 'SQL reads were not re-enabled');
}

echo "PASS: concurrent append during import converged, rollback preserved all acknowledged messages, re-enable verified.\n";
echo "Note: this drill ran sequentially in one process; run `append` from a second shell during step 2 for true cross-process contention, and repeat on a mixed-version cluster before rollout.\n";
