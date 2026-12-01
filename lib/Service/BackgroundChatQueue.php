<?php
declare(strict_types=1);

namespace OCA\EvaAi\Service;

use OCP\IConfig;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/** Durable, per-user queue for chat requests that outlive a browser tab. */
final class BackgroundChatQueue {
    public const KEY = 'background_chat_queue';
    public const HISTORY_KEY = 'background_chat_history';
    private const USERS_KEY = 'background_chat_users';
    private const USERS_MIGRATED_KEY = 'background_chat_users_migrated';
    private const MAX_ITEMS = 10;
    private const MAX_MESSAGE_CHARS = 20000;
    private const MAX_HISTORY_ITEMS = 100;
    /** Serialized byte budgets: character caps alone do not bound storage. */
    private const MAX_REQUEST_BYTES = 1048576;
    private const MAX_QUEUE_BYTES = 8388608;
    private const MAX_HISTORY_BYTES = 2097152;
    public const MAX_RUNTIME_SECONDS = 300;
    private const MAX_HISTORY_RUNS = 30;

    public function __construct(private IConfig $config, private ILockingProvider $locks, private LoggerInterface $logger) {}

    public function enqueue(string $user, string $chatId, string $message, array $history, ?string $requestedId = null): ?string {
        return $this->enqueueRequest($user, $chatId, $message, $history, $requestedId)['id'] ?? null;
    }

    /**
     * @return array{id?:string,duplicate?:bool,error?:string}|null
     *         `error` is one of `invalid`, `message_too_large`, `queue_full`
     *         or `storage_budget` when the request is rejected.
     */
    public function enqueueRequest(string $user, string $chatId, string $message, array $history, ?string $requestedId = null): ?array {
        $message = trim($message);
        if ($user === '' || $chatId === '' || $message === '') return ['error' => 'invalid'];
        if (mb_strlen($message) > self::MAX_MESSAGE_CHARS) return ['error' => 'message_too_large'];
        $cleanHistory = [];
        foreach (array_slice($history, -self::MAX_HISTORY_ITEMS) as $item) {
            if (!is_array($item)) continue;
            $role = (string)($item['role'] ?? '');
            $content = (string)($item['content'] ?? '');
            if (!in_array($role, ['user', 'assistant'], true) || trim($content) === '') continue;
            $cleanHistory[] = ['role' => $role, 'content' => mb_substr($content, 0, 20000)];
        }
        // Bound the serialized size of one queued request. When the history
        // exceeds the per-request budget the oldest turns are dropped first;
        // the current message and the most recent context are retained.
        $cleanHistory = $this->boundToByteBudget($cleanHistory, self::MAX_REQUEST_BYTES - $this->encodedLength($message) - 512);
        return $this->withLock($user, function () use ($user, $chatId, $message, $cleanHistory, $requestedId): ?array {
            $items = $this->read($user);
            $history = $this->readHistory($user);
            // Keep terminal failures long enough for the UI/API to show them,
            // but garbage-collect old records so they cannot fill the queue.
            $cutoff = time() - 86400;
            $items = array_values(array_filter($items, static fn(array $item): bool =>
                (($item['status'] ?? '') !== 'failed' || (int)($item['finishedAt'] ?? 0) > $cutoff)
                && (($item['status'] ?? '') !== 'cancelled' || (int)($item['finishedAt'] ?? 0) > $cutoff)));

            $validRequestedId = is_string($requestedId) && preg_match('/^[A-Za-z0-9_-]{8,80}$/D', $requestedId) === 1;
            $requestHash = $this->requestFingerprint($chatId, $message, $cleanHistory);
            if ($validRequestedId) {
                $requestIdFound = false;
                foreach (array_merge($items, $history) as $existing) {
                    if (($existing['id'] ?? null) !== $requestedId) continue;
                    $requestIdFound = true;
                    $existingHash = (string)($existing['requestHash'] ?? '');
                    // Older queue entries did not store a fingerprint. Their full
                    // message/history are still available, while completion history
                    // may contain only a shortened display message.
                    if ($existingHash === '' && isset($existing['history']) && is_array($existing['history'])) {
                        $existingHash = $this->requestFingerprint(
                            (string)($existing['chatId'] ?? ''),
                            (string)($existing['message'] ?? ''),
                            $existing['history'],
                        );
                    }
                    if ($existingHash !== '' && hash_equals($existingHash, $requestHash)) {
                        continue;
                    }
                    // An identifier is scoped to one immutable request. Do not
                    // replace a different active or recently completed request.
                    throw new \DomainException('This background request ID was already used for a different request.');
                }
                if ($requestIdFound) return ['id' => $requestedId, 'duplicate' => true];
            }

            // Preserve legacy deduplication for clients without a stable request
            // ID. With an ID, the ID itself is the idempotency key; equal prompts
            // from separate user actions remain separate requests.
            if (!$validRequestedId) {
                foreach ($items as $item) {
                    if (($item['chatId'] ?? '') === $chatId && ($item['message'] ?? '') === $message && in_array(($item['status'] ?? ''), ['pending', 'running', 'paused'], true)) return ['id' => (string)$item['id'], 'duplicate' => true];
                }
            }
            $active = count(array_filter($items, static fn(array $item): bool => in_array(($item['status'] ?? ''), ['pending', 'running', 'paused'], true)));
            if ($active >= self::MAX_ITEMS) return ['error' => 'queue_full'];
            $id = $validRequestedId ? $requestedId : 'bg_' . date('YmdHis') . '_' . bin2hex(random_bytes(5));
            if (!$validRequestedId) {
                while ($this->requestIdExists($id, $items, $history)) {
                    $id = 'bg_' . date('YmdHis') . '_' . bin2hex(random_bytes(5));
                }
            }
            $item = ['id' => $id, 'requestHash' => $requestHash, 'traceId' => bin2hex(random_bytes(16)), 'chatId' => $chatId, 'message' => $message, 'history' => $cleanHistory, 'status' => 'pending', 'attempts' => 0, 'steps' => 0, 'created' => time(), 'deadline' => time() + self::MAX_RUNTIME_SECONDS, 'availableAt' => time() + 15];
            // Aggregate byte budget for the whole serialized queue record:
            // reject the enqueue instead of letting per-user config storage
            // grow without bound while ten large requests are active.
            if ($this->encodedLength(array_merge($items, [$item])) > self::MAX_QUEUE_BYTES) {
                $this->logger->info('eva_ai: background chat queue byte budget reached', ['user' => $user]);
                return ['error' => 'storage_budget'];
            }
            $items[] = $item;
            $this->write($user, $items);
            $this->rememberUser($user);
            return ['id' => $id, 'duplicate' => false];
        });
    }

    /** Claim one due item; stale running claims are recoverable after 10 min. */
    public function claim(string $user): ?array {
        return $this->withLock($user, function () use ($user): ?array {
            $items = $this->read($user); $now = time(); $changed = false;
            foreach ($items as &$item) {
                $status = (string)($item['status'] ?? 'pending');
                $stale = $status === 'running' && $now - (int)($item['claimedAt'] ?? 0) > 600;
                // A worker can disappear after cancellation was requested.
                // Finalize that stale claim so it cannot remain invisible to
                // every future worker forever.
                if ($stale && !empty($item['cancelRequested'])) {
                    $item['status'] = 'cancelled';
                    $item['finishedAt'] = $now;
                    $item['updatedAt'] = $now;
                    $changed = true;
                    continue;
                }
                if (($status === 'pending' || $stale) && empty($item['cancelRequested']) && (int)($item['availableAt'] ?? 0) <= $now) {
                    $item['status'] = 'running'; $item['claimedAt'] = $now; $item['attempts'] = (int)($item['attempts'] ?? 0) + 1; $changed = true;
                    $claimed = $item; break;
                }
            }
            unset($item);
            if ($changed) $this->write($user, $items);
            return $claimed ?? null;
        });
    }

    public function complete(string $user, string $id, ?string $answer = null): void {
        $this->withLock($user, function () use ($user, $id, $answer): void {
            $items = $this->read($user); $remaining = []; $completed = null;
            foreach ($items as $item) {
                if (($item['id'] ?? '') === $id) { $completed = $item; continue; }
                $remaining[] = $item;
            }
            if ($completed !== null) {
                $history = $this->readHistory($user);
                $history[] = [
                    'id' => (string)$id, 'chatId' => (string)($completed['chatId'] ?? ''),
                    'requestHash' => (string)($completed['requestHash'] ?? ''),
                    'message' => mb_strimwidth((string)($completed['message'] ?? ''), 0, 240, '…'),
                    'answer' => mb_strimwidth((string)($answer ?? ''), 0, 1000, '…'),
                    'status' => 'completed', 'created' => (int)($completed['created'] ?? time()), 'finishedAt' => time(),
                    'toolHistory' => array_values(array_slice(is_array($completed['toolHistory'] ?? null) ? $completed['toolHistory'] : [], -50)),
                ];
                // Retention check: keep the newest completed runs within the
                // serialized byte budget in addition to the run-count cap.
                $this->writeHistory($user, $this->boundToByteBudget(array_slice($history, -self::MAX_HISTORY_RUNS), self::MAX_HISTORY_BYTES));
            }
            $this->write($user, $remaining);
        });
    }
    public function markTimedOut(string $user, string $id): void {
        $this->mutate($user, static function (array $items) use ($id): array {
            foreach ($items as &$item) if (($item['id'] ?? '') === $id && ($item['status'] ?? '') === 'running') { $item['status'] = 'failed'; $item['error'] = 'Background run exceeded its time limit.'; $item['finishedAt'] = time(); }
            unset($item); return $items;
        });
    }
    /** Return queue progress without exposing the stored conversation history. */
    public function status(string $user): array {
        return $this->withLock($user, function () use ($user): array {
            $out = [];
            foreach ($this->read($user) as $item) {
                $out[] = [
                    'id' => (string)($item['id'] ?? ''),
                    'chatId' => (string)($item['chatId'] ?? ''),
                    'status' => in_array(($item['status'] ?? ''), ['pending', 'running', 'paused', 'failed', 'cancelled'], true) ? (string)$item['status'] : 'pending',
                    'attempts' => max(0, (int)($item['attempts'] ?? 0)),
                    'created' => max(0, (int)($item['created'] ?? 0)),
                    'claimedAt' => max(0, (int)($item['claimedAt'] ?? 0)),
                    'message' => mb_strimwidth((string)($item['message'] ?? ''), 0, 240, '…'),
                    'error' => mb_strimwidth((string)($item['error'] ?? ''), 0, 500, '…'),
                    'phase' => in_array(($item['phase'] ?? ''), ['queued', 'model', 'tool', 'tool_result', 'finalizing'], true) ? (string)$item['phase'] : 'queued',
                    'tool' => mb_strimwidth((string)($item['tool'] ?? ''), 0, 100, '…'),
                    'toolHistory' => array_values(array_slice(is_array($item['toolHistory'] ?? null) ? $item['toolHistory'] : [], -50)),
                    'updatedAt' => max(0, (int)($item['updatedAt'] ?? $item['claimedAt'] ?? $item['created'] ?? 0)),
                    'steps' => max(0, (int)($item['steps'] ?? 0)),
                    'deadline' => max(0, (int)($item['deadline'] ?? 0)),
                    'queuedFor' => max(0, time() - (int)($item['created'] ?? time())),
                ];
            }
            foreach ($this->readHistory($user) as $item) {
                if (($item['status'] ?? '') !== 'completed') continue;
                $out[] = [
                    'id' => (string)($item['id'] ?? ''), 'chatId' => (string)($item['chatId'] ?? ''),
                    'status' => 'completed', 'attempts' => 1, 'created' => max(0, (int)($item['created'] ?? 0)),
                    'claimedAt' => 0, 'message' => mb_strimwidth((string)($item['message'] ?? ''), 0, 240, '…'),
                    'answer' => mb_strimwidth((string)($item['answer'] ?? ''), 0, 1000, '…'), 'error' => '',
                    'phase' => 'completed', 'tool' => '', 'updatedAt' => max(0, (int)($item['finishedAt'] ?? 0)),
                    'steps' => 0, 'deadline' => 0, 'finishedAt' => max(0, (int)($item['finishedAt'] ?? 0)),
                    'toolHistory' => array_values(array_slice(is_array($item['toolHistory'] ?? null) ? $item['toolHistory'] : [], -50)),
                ];
            }
            usort($out, static fn(array $a, array $b): int => ((int)($b['updatedAt'] ?? $b['created'] ?? 0)) <=> ((int)($a['updatedAt'] ?? $a['created'] ?? 0)));
            return $out;
        }, ILockingProvider::LOCK_SHARED) ?? [];
    }

    /** Persist coarse-grained progress so the UI can explain what EVA is doing. */
    public function updateProgress(string $user, string $id, string $phase, ?string $tool = null, ?array $arguments = null): void {
        $phase = in_array($phase, ['queued', 'model', 'tool', 'tool_result', 'finalizing'], true) ? $phase : 'model';
        $this->mutate($user, function (array $items) use ($id, $phase, $tool, $arguments): array {
            foreach ($items as &$item) if (($item['id'] ?? '') === $id && ($item['status'] ?? '') === 'running') {
                $item['phase'] = $phase; $item['tool'] = $tool !== null ? mb_substr($tool, 0, 100) : ''; $item['updatedAt'] = time();
                if ($tool !== null && trim($tool) !== '') {
                    $history = is_array($item['toolHistory'] ?? null) ? $item['toolHistory'] : [];
                    $entry = ['tool' => mb_substr($tool, 0, 100), 'phase' => $phase, 'at' => time()];
                    if (is_array($arguments) && $arguments !== []) {
                        $redact = static function (mixed $value, int $depth = 0) use (&$redact): mixed {
                            if ($depth > 3) return '[…]';
                            if (is_array($value)) {
                                $out = [];
                                foreach (array_slice($value, 0, 20, true) as $key => $child) {
                                    $name = (string)$key;
                                    if (preg_match('/token|password|secret|api.?key|authorization|content|stdin/i', $name)) {
                                        $out[$name] = '[redacted]';
                                    } else {
                                        $out[$name] = $redact($child, $depth + 1);
                                    }
                                }
                                return $out;
                            }
                            if (is_scalar($value) || $value === null) return mb_strimwidth((string)$value, 0, 160, '…');
                            return '[value]';
                        };
                        $safe = $redact($arguments);
                        if ($phase === 'tool_result') {
                            // Keep the execution trace intelligible: the
                            // payload passed to the progress callback contains
                            // the bounded result as well as status/timing. Do
                            // not label those values as command arguments.
                            if (array_key_exists('ok', $safe)) $entry['ok'] = (bool)$safe['ok'];
                            if (array_key_exists('error', $safe) && $safe['error'] !== '') $entry['error'] = $safe['error'];
                            if (array_key_exists('result', $safe)) $entry['result'] = $safe['result'];
                            if (array_key_exists('elapsed_ms', $safe)) $entry['elapsed_ms'] = max(0, (int)$safe['elapsed_ms']);
                        } elseif ($safe !== []) {
                            $entry['arguments'] = $safe;
                        }
                    }
                    $history[] = $entry;
                    $item['toolHistory'] = array_slice($history, -50);
                }
                if ($phase === 'tool') $item['steps'] = (int)($item['steps'] ?? 0) + 1;
            }
            unset($item); return $items;
        });
    }

    /** Request cancellation; running workers observe this flag between steps. */
    public function cancel(string $user, string $id): bool {
        return (bool)$this->withLock($user, function () use ($user, $id): bool {
            $items = $this->read($user); $changed = false; $found = false;
            foreach ($items as &$item) if (($item['id'] ?? '') === $id) {
                $found = true; $changed = true;
                if (($item['status'] ?? '') === 'running') $item['cancelRequested'] = true;
                else { $item['status'] = 'cancelled'; $item['finishedAt'] = time(); }
            }
            unset($item);
            if ($changed) $this->write($user, $items);
            return $found;
        }) ?? false;
    }

    /** Pause a queued run before a worker claims it. */
    public function pause(string $user, string $id): bool {
        return (bool)$this->withLock($user, function () use ($user, $id): bool {
            $items = $this->read($user); $found = false; $changed = false;
            foreach ($items as &$item) if (($item['id'] ?? '') === $id) {
                $found = true;
                if (($item['status'] ?? '') === 'pending') { $item['status'] = 'paused'; $item['updatedAt'] = time(); $changed = true; }
            }
            unset($item); if ($changed) $this->write($user, $items); return $found;
        }) ?? false;
    }

    /** Resume a paused run immediately; its deadline remains unchanged. */
    public function resume(string $user, string $id): bool {
        return (bool)$this->withLock($user, function () use ($user, $id): bool {
            $items = $this->read($user); $found = false; $changed = false;
            foreach ($items as &$item) if (($item['id'] ?? '') === $id) {
                $found = true;
                if (($item['status'] ?? '') === 'paused') { $item['status'] = 'pending'; $item['availableAt'] = time(); $item['updatedAt'] = time(); $changed = true; }
            }
            unset($item); if ($changed) $this->write($user, $items); return $found;
        }) ?? false;
    }

    /** Fast, lock-protected cancellation check used by the model/tool loop. */
    public function isCancellationRequested(string $user, string $id): bool {
        return (bool)$this->withLock($user, function () use ($user, $id): bool {
            foreach ($this->read($user) as $item) if (($item['id'] ?? '') === $id) return !empty($item['cancelRequested']) || ($item['status'] ?? '') === 'cancelled';
            return false;
        }, ILockingProvider::LOCK_SHARED);
    }
    /** Retry a failed run; returns true when the item became terminal. */
    public function retry(string $user, string $id, string $error): bool {
        return (bool)$this->withLock($user, function () use ($user, $id, $error): bool {
            $items = $this->read($user);
            $terminal = false;
            $found = false;
            foreach ($items as &$item) if (($item['id'] ?? '') === $id) {
                $found = true;
                $attempts = (int)($item['attempts'] ?? 1);
                if ($attempts >= 3) {
                    $item['status'] = 'failed';
                    $item['error'] = mb_substr($error, 0, 500);
                    $item['finishedAt'] = time();
                    $terminal = true;
                } else {
                    $item['status'] = 'pending';
                    $item['availableAt'] = time() + min(300, 30 * $attempts);
                }
            }
            unset($item);
            if ($found) $this->write($user, $items);
            return $terminal;
        }) ?? false;
    }
    /**
     * Return users with queued work. IConfig::getUsersForUserValue requires a
     * third (exact-value) argument and therefore cannot enumerate a JSON queue
     * whose value differs per user; the old two-argument call always threw and
     * silently left every agent run stuck in `pending`.
     */
    public function users(): array {
        try {
            $raw = $this->config->getAppValue(AppConfig::APP, self::USERS_KEY, '[]');
            $indexed = json_decode($raw, true);
            $users = is_array($indexed) ? array_values(array_unique(array_filter(array_map('strval', $indexed)))) : [];
            // A one-time fallback discovers queues created before the index was
            // introduced. Subsequent runs use only the bounded app-level list.
            if ($users === [] && $this->config->getAppValue(AppConfig::APP, self::USERS_MIGRATED_KEY, '0') !== '1') {
                $manager = \OCP\Server::get(IUserManager::class);
                foreach ($manager->search('', 10000) as $user) {
                    $uid = (string)$user->getUID();
                    if ($uid !== '' && trim((string)$this->config->getUserValue($uid, AppConfig::APP, self::KEY, '')) !== '') $users[] = $uid;
                }
                // Legacy queues have now been scanned once. Persist the
                // marker even when none were active; otherwise every status
                // poll would enumerate up to 10,000 users again.
                $this->config->setAppValue(AppConfig::APP, self::USERS_MIGRATED_KEY, '1');
            }
            $active = [];
            foreach (array_slice(array_values(array_unique($users)), 0, 10000) as $uid) {
                $queue = json_decode((string)$this->config->getUserValue($uid, AppConfig::APP, self::KEY, '[]'), true);
                $hasActive = is_array($queue) && array_filter($queue, static fn($item): bool => is_array($item) && in_array(($item['status'] ?? 'pending'), ['pending', 'running', 'paused'], true));
                if ($hasActive) $active[] = $uid;
            }
            // Polling status is frequent; avoid a global config write when
            // the indexed user set has not changed. This keeps concurrent
            // chat tabs from creating needless DB contention.
            $normalized = array_values(array_unique(array_map('strval', $active)));
            sort($normalized);
            $existing = is_array($indexed) ? array_values(array_unique(array_map('strval', $indexed))) : [];
            sort($existing);
            if ($normalized !== $existing) {
                $this->config->setAppValue(AppConfig::APP, self::USERS_KEY, json_encode($active, JSON_UNESCAPED_SLASHES) ?: '[]');
            }
            return $active;
        } catch (\Throwable) {
            return [];
        }
    }

    /** Erase both per-user queue records and the global discovery index. */
    public function deleteUserData(string $user): void {
        if ($user === '') return;
		$failed = false;
        try {
            $this->withLock($user, function () use ($user): void {
                $this->config->deleteUserValue($user, AppConfig::APP, self::KEY);
                $this->config->deleteUserValue($user, AppConfig::APP, self::HISTORY_KEY);
            });
        } catch (\Throwable $e) {
            $this->logger->warning('eva_ai: background queue cleanup failed on account deletion', ['user' => $user]);
			$failed = true;
        }
        try {
            $this->withUsersLock(function () use ($user): void {
                $raw = $this->config->getAppValue(AppConfig::APP, self::USERS_KEY, '[]');
                $users = json_decode($raw, true);
                $users = is_array($users) ? array_values(array_unique(array_map('strval', $users))) : [];
                $users = array_values(array_filter($users, static fn(string $uid): bool => $uid !== $user));
                $this->config->setAppValue(AppConfig::APP, self::USERS_KEY, json_encode($users, JSON_UNESCAPED_SLASHES) ?: '[]');
            });
        } catch (\Throwable $e) {
            $this->logger->warning('eva_ai: background queue user index cleanup failed', ['user' => $user]);
			$failed = true;
        }
		if ($failed) throw new \RuntimeException('Background chat queue cleanup was incomplete.');
    }

    private function rememberUser(string $user): void {
        try {
            $this->withUsersLock(function () use ($user): void {
                $raw = $this->config->getAppValue(AppConfig::APP, self::USERS_KEY, '[]');
                $users = json_decode($raw, true);
                $users = is_array($users) ? array_values(array_unique(array_filter(array_map('strval', $users)))) : [];
                if (!in_array($user, $users, true)) {
                    $users[] = $user;
                    $this->config->setAppValue(AppConfig::APP, self::USERS_KEY, json_encode(array_slice($users, -10000), JSON_UNESCAPED_SLASHES) ?: '[]');
                }
            });
        } catch (\Throwable) { /* queue work must never fail on an index hint */ }
    }

    private function withUsersLock(callable $callback): mixed {
        $path = 'eva_ai/bgchat-users';
        $acquired = false;
        try {
            $this->locks->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE, 'EVA background chat users');
            $acquired = true;
            return $callback();
        } finally {
            if ($acquired) $this->locks->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    private function read(string $user): array { $raw = $this->config->getUserValue($user, AppConfig::APP, self::KEY, '[]'); $data = json_decode($raw, true); return is_array($data) ? array_values(array_filter($data, 'is_array')) : []; }
    private function readHistory(string $user): array { $raw = $this->config->getUserValue($user, AppConfig::APP, self::HISTORY_KEY, '[]'); $data = json_decode($raw, true); return is_array($data) ? array_values(array_filter($data, 'is_array')) : []; }

    private function requestFingerprint(string $chatId, string $message, array $history): string {
        $payload = json_encode([$chatId, $message, $history], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $instanceSecret = (string)$this->config->getSystemValue('secret', '');
        return hash_hmac('sha256', $payload === false ? '' : $payload, $instanceSecret);
    }

    private function requestIdExists(string $id, array $items, array $history): bool {
        foreach (array_merge($items, $history) as $item) {
            if (($item['id'] ?? null) === $id) return true;
        }
        return false;
    }

    private function encodedLength(mixed $value): int {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $encoded === false ? 0 : strlen($encoded);
    }

    /**
     * Keep the newest entries of a list whose combined serialized size stays
     * within $budgetBytes. Older entries are dropped first so recent context
     * and the newest completed runs survive.
     */
    private function boundToByteBudget(array $items, int $budgetBytes): array {
        $total = 2; // '[]'
        $keepFrom = count($items);
        for ($i = count($items) - 1; $i >= 0; $i--) {
            $size = $this->encodedLength($items[$i]) + 1; // separating comma
            if ($total + $size > $budgetBytes) break;
            $total += $size;
            $keepFrom = $i;
        }
        return array_values(array_slice($items, $keepFrom));
    }

    private function writeHistory(string $user, array $items): void { if ($items === []) { $this->config->deleteUserValue($user, AppConfig::APP, self::HISTORY_KEY); return; } $this->config->setUserValue($user, AppConfig::APP, self::HISTORY_KEY, $this->encode($items)); }
    private function write(string $user, array $items): void { if ($items === []) { $this->config->deleteUserValue($user, AppConfig::APP, self::KEY); return; } $this->config->setUserValue($user, AppConfig::APP, self::KEY, $this->encode($items)); }
    private function encode(array $items): string { return json_encode(array_values($items), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]'; }
    private function mutate(string $user, callable $fn): void { $this->withLock($user, function () use ($user, $fn): void { $this->write($user, $fn($this->read($user))); }); }
    private function withLock(string $user, callable $fn): mixed {
        $path = 'eva_ai/bgchat/' . substr(hash('sha256', $user), 0, 40);
        $acquired = false;
        $lastError = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $this->locks->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE, 'EVA background chat');
                $acquired = true;
                break;
            } catch (\Throwable $e) {
                $lastError = $e;
                if ($attempt < 2) {
                    usleep(50000 * ($attempt + 1));
                }
            }
        }
        if (!$acquired) {
            $this->logger->warning('eva_ai: background chat queue lock unavailable; operation not applied', [
                'user' => $user,
                'exception' => $lastError?->getMessage(),
            ]);
            throw new \RuntimeException('Background chat queue is temporarily busy; please retry.', 0, $lastError);
        }
        try {
            return $fn();
        } finally {
            try {
                $this->locks->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE);
            } catch (\Throwable $e) {
                $this->logger->warning('eva_ai: background chat queue lock release failed', [
                    'user' => $user,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }
}
