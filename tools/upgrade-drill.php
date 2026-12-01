<?php

declare(strict_types=1);

/**
 * Upgrade-drill fixture for the CI upgrade job (issue #994).
 *
 * Runs inside the Nextcloud CI container against a real installation:
 *
 *   php tools/upgrade-drill.php seed   --nc=/srv/nextcloud --user=admin
 *   php tools/upgrade-drill.php verify --nc=/srv/nextcloud --user=admin
 *
 * `seed` creates a conversation and a user setting through the app's real
 * services on the *previous* release, `verify` reads them back through the
 * same services on the *candidate* release after `occ upgrade`. Both steps
 * print a single JSON line on stdout; any failure exits non-zero.
 *
 * The script bootstraps Nextcloud itself, so it must run where the app code
 * is enabled inside the target installation. It never contacts providers.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "upgrade-drill.php must run on the CLI.\n");
    exit(2);
}

$options = getopt('', ['nc:', 'user::', 'chat::']);
$mode = $argv[1] ?? '';
$ncRoot = rtrim((string)($options['nc'] ?? '/srv/nextcloud'), '/');
$user = (string)($options['user'] ?? 'admin');
$expectedChat = (string)($options['chat'] ?? '');

if (!in_array($mode, ['seed', 'verify'], true) || !is_dir($ncRoot . '/lib/public')) {
    fwrite(STDERR, "Usage: php tools/upgrade-drill.php seed|verify --nc=/path/to/nextcloud [--user=admin] [--chat=<id>]\n");
    exit(2);
}
if ($user === '' || !preg_match('/^[a-zA-Z0-9@._-]{1,64}$/', $user)) {
    fwrite(STDERR, "Invalid --user value.\n");
    exit(2);
}

// lib/base.php performs the full Nextcloud bootstrap (same entry occ uses).
require $ncRoot . '/lib/base.php';

const DRILL_CHAT_TITLE = 'Upgrade drill conversation';
const DRILL_USER_TEXT = 'upgrade-drill-user-marker-7f3a';
const DRILL_ASSISTANT_TEXT = 'upgrade-drill-assistant-marker-9c1e';
const DRILL_SETTING_VALUE = 'upgrade-drill-model-4d2b';

function drillFail(string $message): never {
    fwrite(STDERR, 'upgrade-drill: ' . $message . "\n");
    exit(1);
}

function drillService(string $class): object {
    try {
        return \OCP\Server::get($class);
    } catch (\Throwable $e) {
        drillFail('cannot resolve ' . $class . ': ' . $e->getMessage());
    }
}

/** Build ChatStore through the app DI container when Server::get cannot. */
function drillChatStore(): \OCA\EvaAi\Service\ChatStore {
    try {
        return \OCP\Server::get(\OCA\EvaAi\Service\ChatStore::class);
    } catch (\Throwable) {
        // Fall through to explicit construction with core services only.
    }
    $crypto = null;
    try {
        $crypto = \OCP\Server::get(\OCP\Security\ICrypto::class);
    } catch (\Throwable) {
    }
    $sqlChats = null;
    try {
        $sqlChats = new \OCA\EvaAi\Db\EncryptedChatRepository(
            \OCP\Server::get(\OCP\DB\IDBConnection::class),
            $crypto ?? drillFail('ICrypto unavailable for SQL chat repository')
        );
    } catch (\Throwable) {
        $sqlChats = null;
    }
    try {
        return new \OCA\EvaAi\Service\ChatStore(
            \OCP\Server::get(\OCP\Files\AppData\IAppDataFactory::class),
            \OCP\Server::get(\Psr\Log\LoggerInterface::class),
            \OCP\Server::get(\OCP\Lock\ILockingProvider::class),
            $crypto,
            $sqlChats,
            null
        );
    } catch (\Throwable $e) {
        drillFail('cannot construct ChatStore: ' . $e->getMessage());
    }
}

if ($mode === 'seed') {
    $store = drillChatStore();
    $chat = $store->create($user, DRILL_CHAT_TITLE);
    $id = (string)($chat['id'] ?? '');
    if ($id === '') {
        drillFail('ChatStore::create returned no chat id');
    }
    $store->append($user, $id, 'user', DRILL_USER_TEXT);
    $store->append($user, $id, 'assistant', DRILL_ASSISTANT_TEXT);

    // A per-user app setting that survives the upgrade untouched.
    $config = drillService(\OCA\EvaAi\Service\AppConfig::class);
    if ($config instanceof \OCA\EvaAi\Service\AppConfig) {
        $config->setUserId($user);
        $config->set('chat_model', DRILL_SETTING_VALUE);
    } else {
        \OCP\Server::get(\OCP\IConfig::class)
            ->setUserValue($user, 'eva_ai', 'chat_model', DRILL_SETTING_VALUE);
    }

    echo json_encode(['ok' => true, 'chat' => $id, 'user' => $user], JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

// verify
$store = drillChatStore();
$chats = $store->list($user);
$found = null;
foreach ($chats as $entry) {
    if (($entry['title'] ?? '') === DRILL_CHAT_TITLE) {
        $found = (string)$entry['id'];
        break;
    }
}
if ($found === null) {
    drillFail('seeded conversation not listed after upgrade');
}
if ($expectedChat !== '' && $found !== $expectedChat) {
    drillFail("chat id changed across upgrade: seeded {$expectedChat}, found {$found}");
}
$chat = $store->get($user, $found);
$messages = is_array($chat['messages'] ?? null) ? $chat['messages'] : [];
$texts = array_map(static fn($m) => (string)($m['text'] ?? ''), $messages);
$joined = implode("\n", $texts);
foreach ([DRILL_USER_TEXT, DRILL_ASSISTANT_TEXT] as $marker) {
    if (!str_contains($joined, $marker)) {
        drillFail("seeded message marker missing after upgrade: {$marker}");
    }
}

$setting = '';
$config = drillService(\OCA\EvaAi\Service\AppConfig::class);
if ($config instanceof \OCA\EvaAi\Service\AppConfig) {
    $config->setUserId($user);
    $setting = $config->get('chat_model');
} else {
    $setting = \OCP\Server::get(\OCP\IConfig::class)->getUserValue($user, 'eva_ai', 'chat_model', '');
}
if ($setting !== DRILL_SETTING_VALUE) {
    drillFail("user setting did not survive upgrade (got '{$setting}')");
}

echo json_encode(['ok' => true, 'chat' => $found, 'messages' => count($messages), 'setting' => $setting], JSON_UNESCAPED_SLASHES) . "\n";
exit(0);
