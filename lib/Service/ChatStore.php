<?php

declare(strict_types=1);

namespace OCA\EvaAi\Service;

use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Lock\ILockingProvider;
use OCP\Security\ICrypto;
use OCA\EvaAi\Db\EncryptedChatRepository;
use Psr\Log\LoggerInterface;

/**
 * Persistiert Chats pro Benutzer als JSON im AppData-Verzeichnis.
 * Jeder Chat: {id, title, created, updated, messages:[{role,text}]}
 *
 * User namespaces are derived from a SHA-256 hash of the exact Nextcloud user
 * ID, so distinct IDs (LDAP/SSO formats like `john@example.com`) can never
 * collide (Issue #8). Legacy folders created by the old lossy slug are still
 * read for backwards compatibility and migrated lazily.
 */
class ChatStore {
    // How many messages of one conversation are kept. Older messages are not
    // silently destroyed: every drop is counted on the chat so the UI can tell
    // the user that the beginning of the conversation was trimmed (Issue #96).
    private const MAX_MESSAGES = 1000;
    private const MAX_TITLE = 60;
    private const SNIPPET_RADIUS = 60;
    /** @var array<string,string> raw chat payloads read under the user lock */
    private array $rawSnapshots = [];
    /** @var array<string,list<array<string,mixed>>> decoded snapshots for SQL diff writes */
    private array $chatSnapshots = [];
    /** @var array<string,bool> per-request cache for the SQL canary flag */
    private array $sqlReadModes = [];

    public function __construct(
        private IAppDataFactory $appDataFactory,
        private LoggerInterface $logger,
        private ILockingProvider $lockingProvider,
        private ?ICrypto $crypto = null,
        private ?EncryptedChatRepository $sqlChats = null,
        private ?UsageMetrics $usageMetrics = null,
        private ?TraceContext $traceContext = null
    ) {
    }

    /**
     * List the user's chats, newest first. Archived chats are hidden from the
     * default list; pass $includeArchived to get them back (Issue #87).
     *
     * With $search the list is filtered to chats whose title or any message
     * contains the needle (case-insensitive); message hits add a short snippet
     * around the first match and a count of matching messages, so the chat list
     * can find content, not only titles (Issue #152).
     *
     * @return list<array{id:string,title:string,created:int,updated:int,count:int,pinned:bool,folder:string,tags:list<string>,archived:bool,snippet?:string,matchCount?:int,trimmed?:int}>
     */
    public function list(string $user, ?string $search = null, bool $includeArchived = false): array {
        return $this->withUserLock($user, function () use ($user, $search, $includeArchived): array {
            if ($this->sqlReadsEnabled($user)) {
                try {
                    return $this->listFromSql($user, $search, $includeArchived);
                } catch (\Throwable $e) {
                    $this->logger->error('eva_ai: SQL chat list failed', ['user' => $user]);
                    throw $e;
                }
            }
            $all = $this->read($user);
            $needle = $search !== null ? mb_strtolower(trim($search)) : '';
            $out = [];
            foreach ($all as $chat) {
                if (!$includeArchived && !empty($chat['archived'])) {
                    continue;
                }
                $messages = $chat['messages'] ?? [];
                $entry = [
                    'id' => $chat['id'] ?? '',
                    // Legacy chats store a hardcoded German default title; it
                    // is normalized away here so each client can render its
                    // own translated "New chat" placeholder instead.
                    'title' => $this->displayTitle($chat),
                    'created' => $chat['created'] ?? 0,
                    'updated' => $chat['updated'] ?? 0,
                    'count' => count($messages),
                    'trimmed' => (int)($chat['trimmed'] ?? 0),
                    // Organisational metadata (Issue #87); missing on legacy
                    // chats and defaulted so old data keeps working unchanged.
                    'pinned' => !empty($chat['pinned']),
                    'folder' => (string)($chat['folder'] ?? ''),
                    'tags' => $this->normalizeTags($chat['tags'] ?? []),
                    'archived' => !empty($chat['archived']),
                    // Per-chat RAG folder scope (Issue #88); empty = global.
                    'scopePath' => (string)($chat['scopePath'] ?? ''),
                    // Per-chat custom instructions (Issue #90): a free-text
                    // system-prompt override plus an optional preset persona.
                    'instructions' => (string)($chat['instructions'] ?? ''),
                    'persona' => (string)($chat['persona'] ?? ''),
                ];
                if ($needle !== '') {
                    $titleHit = mb_strpos(mb_strtolower($entry['title']), $needle) !== false;
                    $snippet = null;
                    $matchCount = 0;
                    foreach ($messages as $m) {
                        $text = (string)($m['text'] ?? '');
                        if ($text === '' || mb_stripos($text, $needle) === false) {
                            continue;
                        }
                        $matchCount++;
                        if ($snippet === null) {
                            $snippet = $this->snippetAround($text, $needle);
                        }
                    }
                    if (!$titleHit && $matchCount === 0) {
                        continue; // No hit in title or content.
                    }
                    if ($matchCount > 0) {
                        $entry['snippet'] = $snippet ?? '';
                        $entry['matchCount'] = $matchCount;
                    }
                }
                $out[] = $entry;
            }
            // Pinned chats first, then by most recently updated.
            usort($out, static fn($a, $b) => ($b['pinned'] <=> $a['pinned']) ?: ($b['updated'] <=> $a['updated']));
            return $out;
        }, ILockingProvider::LOCK_SHARED);
    }

    /** @return array{chats:list<array<string,mixed>>,nextOffset:?int,total:int,activeTotal:int} */
    public function listPage(string $user, int $offset = 0, int $limit = 50, bool $includeArchived = true): array {
        $offset = max(0, $offset);
        $limit = min(100, max(1, $limit));
        $all = $this->list($user, null, $includeArchived);
        $page = array_slice($all, $offset, $limit);
        $next = $offset + count($page);
        return ['chats' => $page, 'nextOffset' => $next < count($all) ? $next : null,
            'total' => count($all), 'activeTotal' => count(array_filter($all, static fn(array $chat): bool => empty($chat['archived'])))];
    }

    /** Direct keyset page for normalized SQL storage; null keeps legacy clients on AppData pagination. */
    public function listSqlCursorPage(string $user, ?int $beforeUpdated, ?string $beforeChatId, int $limit = 50): ?array {
        $limit = min(100, max(1, $limit));
        if (($beforeUpdated === null) !== ($beforeChatId === null)
            || ($beforeChatId !== null && ($beforeChatId === '' || strlen($beforeChatId) > 128))) {
            throw new \InvalidArgumentException('Invalid chat page cursor.');
        }
        if (!$this->sqlReadsEnabled($user)) return null;

        return $this->withUserLock($user, function () use ($user, $beforeUpdated, $beforeChatId, $limit): array {
            $records = $this->sqlChats->metadataPage($user, $limit + 1, $beforeUpdated, $beforeChatId);
            $hasMore = count($records) > $limit;
            if ($hasMore) array_pop($records);
            $chats = [];
            foreach ($records as $record) {
                $chat = $record['metadata'];
                $chat['id'] = $record['id'];
                $chat['created'] = $record['created'];
                $chat['updated'] = $record['updated'];
                $chats[] = [
                    'id' => $record['id'], 'title' => $this->displayTitle($chat),
                    'created' => $record['created'], 'updated' => $record['updated'],
                    'count' => $record['count'], 'trimmed' => (int)($chat['trimmed'] ?? 0),
                    'pinned' => !empty($chat['pinned']), 'folder' => (string)($chat['folder'] ?? ''),
                    'tags' => $this->normalizeTags($chat['tags'] ?? []), 'archived' => !empty($chat['archived']),
                    'scopePath' => (string)($chat['scopePath'] ?? ''),
                    'instructions' => (string)($chat['instructions'] ?? ''), 'persona' => (string)($chat['persona'] ?? ''),
                ];
            }
            $last = $records === [] ? null : $records[count($records) - 1];
            return [
                'chats' => $chats,
                'nextCursor' => $hasMore && $last !== null
                    ? ['beforeUpdated' => $last['updated'], 'beforeChatId' => $last['id']]
                    : null,
            ];
        }, ILockingProvider::LOCK_SHARED);
    }

    /** @return array|null */
    public function get(string $user, string $id): ?array {
        return $this->withChatAwareLock($user, $id, function () use ($user, $id): ?array {
            if ($this->sqlReadsEnabled($user)) {
                try {
                    $chat = $this->sqlChats->chat($user, $id);
                    if ($chat !== null) {
                        $chat['title'] = $this->displayTitle($chat);
                        unset($chat['regenerate']);
                        return $chat;
                    }
                    return null;
                } catch (\Throwable $e) {
                    $this->logger->error('eva_ai: SQL chat read failed', ['user' => $user]);
                    throw $e;
                }
            }
            foreach ($this->read($user) as $chat) {
                if (($chat['id'] ?? '') === $id) {
                    // Same normalization as list(): the stored German default
                    // title is a display detail, not stored truth.
                    $chat['title'] = $this->displayTitle($chat);
                    // The pending-regeneration marker is internal bookkeeping
                    // and never exposed to clients (Issue #182).
                    unset($chat['regenerate']);
                    return $chat;
                }
            }
            return null;
        }, ILockingProvider::LOCK_SHARED);
    }

    public function create(string $user, ?string $title = null): array {
        return $this->withUserLock($user, function () use ($user, $title): array {
            if ($this->sqlReadsEnabled($user)) {
                $beforeUpdated = null;
                $beforeChatId = null;
                do {
                    // Reuse checks need only encrypted metadata for empty rows;
                    // loading every message in every conversation here turns a
                    // simple new-chat action into work proportional to history.
                    $records = $this->sqlChats->metadataPage($user, 101, $beforeUpdated, $beforeChatId, true);
                    $hasMore = count($records) > 100;
                    if ($hasMore) array_pop($records);
                    foreach ($records as $record) {
                        $existing = $record['metadata'];
                        $existing['id'] = $record['id'];
                        $existing['created'] = $record['created'];
                        $existing['updated'] = $record['updated'];
                        $existing['messages'] = [];
                        if ($this->isReusableEmptyChat($existing, $title)) {
                            $existing['reused'] = true;
                            $existing['title'] = $this->displayTitle($existing);
                            return $existing;
                        }
                    }
                    if (!$hasMore || $records === []) break;
                    $last = $records[count($records) - 1];
                    $beforeUpdated = $last['updated'];
                    $beforeChatId = $last['id'];
                } while (true);

                $chat = $this->newChat($title);
                $this->sqlChats->writeChat($user, $chat);
                if (isset($this->chatSnapshots[$user])) $this->chatSnapshots[$user][] = $chat;
                return $chat;
            }

            // Keine doppelten leeren Chats: ein noch leerer Chat wird wiederverwendet.
            $all = $this->read($user);
            foreach ($all as $existing) {
                if ($this->isReusableEmptyChat($existing, $title)) {
                    $existing['reused'] = true;
                    $existing['title'] = $this->displayTitle($existing);
                    return $existing;
                }
            }
            $chat = $this->newChat($title);
            $all[] = $chat;
            $this->write($user, $all);
            return $chat;
        });
    }

    private function isReusableEmptyChat(array $chat, ?string $title): bool {
        return count($chat['messages'] ?? []) === 0
            && empty($chat['archived']) && empty($chat['instructions'])
            && empty($chat['scopePath']) && empty($chat['folder'])
            && in_array($chat['persona'] ?? '', ['', 'default'], true)
            && ($title === null || $title === '' || ($chat['title'] ?? '') === $this->clipTitle($title));
    }

    private function newChat(?string $title): array {
        return [
            'id' => 'c' . date('YmdHis') . '-' . bin2hex(random_bytes(4)),
            'title' => $title !== null && $title !== '' ? $this->clipTitle($title) : '',
            'created' => time(),
            'updated' => time(),
            'messages' => [],
            // Monotonic per-chat revision: every mutation bumps it, and
            // regenerate/edit requests validate against it so concurrent
            // edits cannot silently overwrite each other (Issue #182).
            'rev' => 1,
        ];
    }

    public function delete(string $user, string $id): bool {
        return $this->withChatAwareLock($user, $id, function () use ($user, $id): bool {
            if ($this->sqlReadsEnabled($user)) return $this->sqlChats->deleteChat($user, $id);
            $all = $this->read($user);
            $kept = array_values(array_filter($all, static fn($c) => ($c['id'] ?? '') !== $id));
            if (count($kept) === count($all)) {
                return false;
            }
            $this->write($user, $kept);
            return true;
        });
    }

    /**
     * Delete every saved chat belonging to one user and return the number
     * removed. The operation is serialized with the other chat mutations.
     */
    public function deleteAll(string $user): int {
        return $this->withUserLock($user, function () use ($user): int {
            if ($this->sqlReadsEnabled($user)) {
                $count = $this->sqlChats->chatCount($user);
                $this->sqlChats->resetImportedChats($user);
                $this->chatSnapshots[$user] = [];
                return $count;
            }
            $all = $this->read($user);
            $deleted = count($all);
            if ($deleted > 0) {
                $this->write($user, []);
            }
            return $deleted;
        });
    }

    /**
     * Delete every chat whose last activity (updated) is older than $days
     * days (Issue: chat retention). Chats are matched on their update
     * timestamp so actively used conversations are never touched. Returns the
     * number of removed chats; 0 when there is nothing to delete. A value of
     * 0 or less disables the cleanup entirely.
     */
    public function deleteOlderThan(string $user, int $days): int {
        if ($days <= 0) {
            return 0;
        }
        $cutoff = time() - $days * 86400;
        return $this->withUserLock($user, function () use ($user, $cutoff): int {
            if ($this->sqlReadsEnabled($user)) return $this->sqlChats->deleteOlderThan($user, $cutoff);
            $all = $this->read($user);
            if ($all === []) {
                return 0;
            }
            // Chats without a usable timestamp are never deleted: their
            // activity is unknown, so retention must not remove them.
            $kept = array_values(array_filter($all, static fn($c) => (int)($c['updated'] ?? 0) <= 0 || (int)$c['updated'] > $cutoff));
            $deleted = count($all) - count($kept);
            if ($deleted > 0) {
                $this->write($user, $kept);
            }
            return $deleted;
        });
    }

    /**
     * Full export of every saved chat (messages included), used by the GDPR
     * data-export endpoint (Issue #83). Serialized like every other chat read.
     *
     * @return list<array<string,mixed>>
     */
    public function exportAll(string $user): array {
        return $this->withUserLock($user, function () use ($user): array {
            return $this->read($user);
        }, ILockingProvider::LOCK_SHARED);
    }

    /** Export a migration snapshot and fingerprint only the stored ciphertext. */
    public function migrationSnapshot(string $user): array {
        return $this->withUserLock($user, function () use ($user): array {
            $chats = $this->read($user);
            return ['chats' => $chats, 'sourceHash' => hash('sha256', $this->rawSnapshots[$user] ?? '')];
        }, ILockingProvider::LOCK_SHARED);
    }

    /** Serialize a bounded SQL import batch with chat writes and account erasure. */
    public function withMigrationLock(string $user, callable $operation): mixed {
        return $this->withUserLock($user, $operation, ILockingProvider::LOCK_EXCLUSIVE);
    }

    /** Hold the same lock as chat mutations while validating the source fingerprint. */
    public function withMigrationSourceLock(string $user, callable $operation): mixed {
        return $this->withUserLock($user, function () use ($user, $operation): mixed {
            return $operation(hash('sha256', $this->rootFor($user)->getContent()));
        }, ILockingProvider::LOCK_EXCLUSIVE);
    }

    /** Restore a full AppData snapshot before disabling an active SQL read path. */
    public function restoreAppDataAndDisableSql(string $user): int {
        return $this->withUserLock($user, function () use ($user): int {
            if (!$this->sqlReadsEnabled($user)) return 0;
            $chats = $this->sqlChats->allChats($user);
            $this->chatSnapshots[$user] = $chats;
            $this->write($user, $chats, true);
            $this->sqlChats->setSqlReadsEnabled($user, false);
            $this->sqlReadModes[$user] = false;
            return count($chats);
        });
    }

    /** Import validated chat history as new chats, never overwriting existing IDs. */
    public function importAll(string $user, array $chats): int {
        return $this->withUserLock($user, function () use ($user, $chats): int {
            $all = $this->read($user);
            $imported = 0;
            foreach (array_slice($chats, 0, 500) as $source) {
                if (!is_array($source)) continue;
                $messages = [];
                foreach (array_slice((array)($source['messages'] ?? []), 0, 500) as $message) {
                    if (!is_array($message) || !in_array($message['role'] ?? '', ['user', 'assistant'], true)) continue;
                    $text = trim((string)($message['text'] ?? ''));
                    if ($text === '' || mb_strlen($text) > 50000) continue;
                    $entry = ['role' => $message['role'], 'text' => $text];
                    $messages[] = $entry;
                }
                if ($messages === []) continue;
                $all[] = ['id' => 'c' . date('YmdHis') . '-' . bin2hex(random_bytes(5)), 'title' => $this->clipTitle((string)($source['title'] ?? '')), 'created' => time(), 'updated' => time(), 'messages' => $messages, 'rev' => 1];
                $imported++;
            }
            if ($imported > 0) $this->write($user, $all);
            return $imported;
        });
    }

    /** List this user's saved prompt templates, newest first. */
    public function listTemplates(string $user): array {
        return $this->withUserLock($user, function () use ($user): array {
            $templates = $this->readTemplatesLocked($user);
            usort($templates, static fn($a, $b) => ((int)($b['updated'] ?? 0)) <=> ((int)($a['updated'] ?? 0)));
            return $templates;
        }, ILockingProvider::LOCK_SHARED);
    }

    /** Create or update one of this user's prompt templates. */
    public function saveTemplate(string $user, array $input): array {
        return $this->withUserLock($user, function () use ($user, $input): array {
            $templates = $this->readTemplatesLocked($user);
            $result = $this->upsertTemplateLocked($templates, $input);
            $this->writeTemplatesLocked($user, $templates);
            return $result;
        });
    }

    /** Delete a prompt template owned by this user. */
    public function deleteTemplate(string $user, string $id): bool {
        return $this->withUserLock($user, function () use ($user, $id): bool {
            $templates = $this->readTemplatesLocked($user);
            $kept = array_values(array_filter($templates, static fn($template) => ($template['id'] ?? '') !== $id));
            if (count($kept) === count($templates)) return false;
            $this->writeTemplatesLocked($user, $kept);
            return true;
        });
    }

    /** Increment usage and return the saved template for the chat picker. */
    public function useTemplate(string $user, string $id): ?array {
        return $this->withUserLock($user, function () use ($user, $id): ?array {
            $templates = $this->readTemplatesLocked($user);
            foreach ($templates as &$template) {
                if (($template['id'] ?? '') !== $id) continue;
                $template['usageCount'] = (int)($template['usageCount'] ?? 0) + 1;
                $template['updated'] = time();
                $result = $template;
                unset($template);
                $this->writeTemplatesLocked($user, $templates);
                return $result;
            }
            unset($template);
            return null;
        });
    }

    /** Import a bounded list of prompt templates without accepting foreign IDs. */
    public function importTemplates(string $user, array $inputs): int {
        return $this->withUserLock($user, function () use ($user, $inputs): int {
            $templates = $this->readTemplatesLocked($user);
            $imported = 0;
            foreach (array_slice($inputs, 0, 100) as $input) {
                if (!is_array($input) || trim((string)($input['name'] ?? '')) === '') continue;
                $this->upsertTemplateLocked($templates, $input, true);
                $imported++;
            }
            if ($imported > 0) $this->writeTemplatesLocked($user, $templates);
            return $imported;
        });
    }

    /** Normalize and save one template while the user's chat lock is held. */
    private function upsertTemplateLocked(array &$templates, array $input, bool $newId = false): array {
        $name = mb_substr(trim((string)($input['name'] ?? '')), 0, 100);
        $body = trim((string)($input['body'] ?? ''));
        if ($name === '' || $body === '' || mb_strlen($body) > 8000) {
            throw new \InvalidArgumentException('A template name and a prompt up to 8,000 characters are required.');
        }
        $id = !$newId ? trim((string)($input['id'] ?? '')) : '';
        $existingIndex = -1;
        if (preg_match('/^t[a-f0-9]{12}$/', $id)) {
            foreach ($templates as $index => $template) if (($template['id'] ?? '') === $id) { $existingIndex = $index; break; }
        }
        $previous = $existingIndex >= 0 ? $templates[$existingIndex] : [];
        $variables = [];
        if (preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $body, $matches)) $variables = array_values(array_unique(array_slice($matches[1], 0, 30)));
        $template = [
            'id' => $existingIndex >= 0 ? $id : 't' . bin2hex(random_bytes(6)),
            'name' => $name,
            'description' => mb_substr(trim((string)($input['description'] ?? $previous['description'] ?? '')), 0, 300),
            'category' => mb_substr(trim((string)($input['category'] ?? $previous['category'] ?? '')), 0, 48),
            'body' => $body,
            'persona' => mb_substr(trim((string)($input['persona'] ?? $previous['persona'] ?? '')), 0, 2000),
            'variables' => $variables,
            'usageCount' => (int)($previous['usageCount'] ?? 0),
            'created' => (int)($previous['created'] ?? time()),
            'updated' => time(),
        ];
        if ($existingIndex >= 0) $templates[$existingIndex] = $template;
        else $templates[] = $template;
        return $template;
    }

    /** @return list<array<string,mixed>> */
    private function readTemplatesLocked(string $user): array {
        try {
            $raw = $this->templatesFile($user)->getContent();
            return $this->decodeStoredList($raw, 'prompt templates');
        } catch (NotFoundException $e) {
            return [];
        }
    }

    private function writeTemplatesLocked(string $user, array $templates): void {
        $json = json_encode($templates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($this->crypto !== null) $json = "EVA-CHAT-1\n" . $this->crypto->encrypt($json);
        $this->templatesFile($user)->putContent($json);
    }

    private function templatesFile(string $user): \OCP\Files\SimpleFS\ISimpleFile {
        $folder = $this->userFolderFor($user);
        if (!$folder->fileExists('templates.json')) $folder->newFile('templates.json', '[]');
        return $folder->getFile('templates.json');
    }

    /**
     * Remove the user's complete chat storage (hashed + legacy folders) when
     * their account is deleted (Issue #83).
     */
    public function deleteUserData(string $user): void {
        $this->withUserLock($user, function () use ($user): void {
			$failed = false;
            try {
                try { $appdata = $this->appDataFactory->get('eva_ai'); }
                catch (NotFoundException) { $appdata = null; }
                try { $chats = $appdata?->getFolder('chats'); }
                catch (NotFoundException) { $chats = null; }
                if ($chats !== null) {
                    $ns = $this->namespaceFor($user);
                    foreach ([$ns, $this->legacySlug($user)] as $candidate) {
                        try { $chats->getFolder($candidate)->delete(); }
                        catch (NotFoundException) { /* No account folder remains. */ }
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('eva_ai: chat cleanup failed for deleted account', ['user' => $user]);
				$failed = true;
            }
            // This uses the same per-user lock as every bounded SQL import
            // batch, so an in-flight migration cannot recreate erased rows.
            try {
                $this->sqlChats?->deleteUserData($user);
            } catch (\Throwable $e) {
                $this->logger->warning('eva_ai: SQL chat cleanup failed for deleted account', ['user' => $user]);
				$failed = true;
            }
            unset($this->chatSnapshots[$user], $this->rawSnapshots[$user], $this->sqlReadModes[$user]);
			if ($failed) throw new \RuntimeException('Chat data cleanup was incomplete.');
        });
    }

    public function setTitle(string $user, string $id, string $title): void {
        $this->withChatAwareLock($user, $id, function () use ($user, $id, $title): void {
            if ($this->sqlReadsEnabled($user)) {
                $record = $this->sqlChats->metadata($user, $id);
                if ($record === null) return;
                $metadata = $record['metadata'];
                $metadata['title'] = $this->clipTitle($title);
                $metadata['updated'] = time();
                $metadata['rev'] = (int)($metadata['rev'] ?? 0) + 1;
                $this->sqlChats->updateMetadata($user, $id, $metadata);
                unset($this->chatSnapshots[$user]);
                return;
            }
            $all = $this->read($user);
            foreach ($all as &$chat) {
                if (($chat['id'] ?? '') === $id) {
                    $chat['title'] = $this->clipTitle($title);
                    $chat['updated'] = time();
                    $chat['rev'] = (int)($chat['rev'] ?? 0) + 1;
                    break;
                }
            }
            unset($chat);
            $this->write($user, $all);
        });
    }

    /**
     * Update organisational chat metadata (Issue #87): pinned, folder and
     * archived. Only the keys present in $meta are touched, legacy chats
     * without the fields keep working. Assigning a chat to a folder that does
     * not exist yet creates that folder on the fly, so the UI can offer
     * "type a new folder name" without a separate round-trip. Returns false
     * only when the chat itself does not exist.
     */
    public function setMeta(string $user, string $id, array $meta): bool {
        // Folder definitions remain a small AppData collection. When changing
        // a folder, hold the user fence while checking the chat, creating the
        // folder and updating metadata so a concurrent delete cannot leave a
        // newly created orphan folder. No conversation history is loaded.
        if (array_key_exists('folder', $meta)) {
            return $this->withUserLock($user, function () use ($user, $id, $meta): bool {
                unset($this->sqlReadModes[$user]);
                if (!$this->sqlReadsEnabled($user)) return $this->updateAppDataChatMetaLocked($user, $id, $meta);
                if ($this->sqlChats->metadata($user, $id) === null) return false;
                $folder = trim((string)$meta['folder']);
                if ($folder !== '') $this->createFolderLocked($user, $folder);
                return $this->updateSqlChatMeta($user, $id, $meta);
            });
        }

        return $this->withChatAwareLock($user, $id, function () use ($user, $id, $meta): bool {
            if ($this->sqlReadsEnabled($user)) return $this->updateSqlChatMeta($user, $id, $meta);
            return $this->updateAppDataChatMetaLocked($user, $id, $meta);
        });
    }

    /** Update one legacy AppData chat while its user-wide lock is held. */
    private function updateAppDataChatMetaLocked(string $user, string $id, array $meta): bool {
        $all = $this->read($user);
        foreach ($all as &$chat) {
            if (($chat['id'] ?? '') !== $id) continue;
            if (array_key_exists('pinned', $meta)) $chat['pinned'] = !empty($meta['pinned']);
            if (array_key_exists('archived', $meta)) $chat['archived'] = !empty($meta['archived']);
            if (array_key_exists('folder', $meta)) {
                $folder = trim((string)$meta['folder']);
                if ($folder !== '') $this->createFolderLocked($user, $folder);
                $chat['folder'] = $folder;
            }
            if (array_key_exists('tags', $meta)) $chat['tags'] = $this->normalizeTags($meta['tags']);
            if (array_key_exists('scopePath', $meta)) $chat['scopePath'] = trim((string)$meta['scopePath']);
            if (array_key_exists('instructions', $meta)) $chat['instructions'] = mb_substr(trim((string)$meta['instructions']), 0, 2000);
            if (array_key_exists('persona', $meta)) $chat['persona'] = trim((string)$meta['persona']);
            $chat['updated'] = time();
            $chat['rev'] = (int)($chat['rev'] ?? 0) + 1;
            unset($chat);
            $this->write($user, $all);
            return true;
        }
        unset($chat);
        return false;
    }

    /** Update one normalized SQL chat while its user or conversation fence is held. */
    private function updateSqlChatMeta(string $user, string $id, array $meta): bool {
        $record = $this->sqlChats->metadata($user, $id);
        if ($record === null) return false;
        $metadata = $record['metadata'];
        if (array_key_exists('pinned', $meta)) $metadata['pinned'] = !empty($meta['pinned']);
        if (array_key_exists('archived', $meta)) $metadata['archived'] = !empty($meta['archived']);
        if (array_key_exists('folder', $meta)) $metadata['folder'] = trim((string)$meta['folder']);
        if (array_key_exists('tags', $meta)) $metadata['tags'] = $this->normalizeTags($meta['tags']);
        if (array_key_exists('scopePath', $meta)) $metadata['scopePath'] = trim((string)$meta['scopePath']);
        if (array_key_exists('instructions', $meta)) $metadata['instructions'] = mb_substr(trim((string)$meta['instructions']), 0, 2000);
        if (array_key_exists('persona', $meta)) $metadata['persona'] = trim((string)$meta['persona']);
        $metadata['updated'] = time();
        $metadata['rev'] = (int)($metadata['rev'] ?? 0) + 1;
        $this->sqlChats->updateMetadata($user, $id, $metadata);
        unset($this->chatSnapshots[$user]);
        return true;
    }

    /**
     * Create a folder. Names are trimmed, capped and de-duplicated; a folder
     * that already exists is returned unchanged (idempotent).
     */
    public function createFolder(string $user, string $name): array {
        return $this->withUserLock($user, function () use ($user, $name): array {
            return $this->createFolderLocked($user, $name);
        });
    }

    /**
     * Create a folder while the per-user lock is already held. Names are
     * trimmed, capped and de-duplicated; an existing folder is returned
     * unchanged (idempotent). Callers must hold the user lock.
     */
    private function createFolderLocked(string $user, string $name): array {
        $folders = $this->foldersLocked($user);
        $clean = $this->clipFolderName($name);
        foreach ($folders as $folder) {
            if (($folder['name'] ?? '') === $clean) {
                return $folder;
            }
        }
        $folder = ['name' => $clean, 'created' => time()];
        $folders[] = $folder;
        $this->writeFoldersLocked($user, $folders);
        return $folder;
    }

    /**
     * Rename a folder (and every chat assigned to it). Returns false when the
     * source folder does not exist or the new name is already taken.
     */
    public function renameFolder(string $user, string $from, string $to): bool {
        return $this->withUserLock($user, function () use ($user, $from, $to): bool {
            unset($this->sqlReadModes[$user]);
            $sqlBacked = $this->sqlReadsEnabled($user);
            $folders = $this->foldersLocked($user);
            $clean = $this->clipFolderName($to);
            $found = false;
            foreach ($folders as &$folder) {
                if (($folder['name'] ?? '') === $from) {
                    if (in_array($clean, array_column($folders, 'name'), true)) {
                        return false;
                    }
                    $folder['name'] = $clean;
                    $found = true;
                    break;
                }
            }
            unset($folder);
            if (!$found) {
                return false;
            }
            $previousFolders = $this->foldersLocked($user);
            $this->writeFoldersLocked($user, $folders);
            if ($sqlBacked) {
                try {
                    $this->sqlChats->reassignFolder($user, $from, $clean);
                } catch (\Throwable $e) {
                    try { $this->writeFoldersLocked($user, $previousFolders); }
                    catch (\Throwable $rollbackError) {
                        $this->logger->error('eva_ai: folder rename rollback failed', ['user' => $user]);
                    }
                    throw $e;
                }
                unset($this->chatSnapshots[$user]);
                return true;
            }
            // Re-point chats that were assigned to the old folder name.
            $all = $this->read($user);
            foreach ($all as &$chat) {
                if (($chat['folder'] ?? '') === $from) {
                    $chat['folder'] = $clean;
                }
            }
            unset($chat);
            $this->write($user, $all);
            return true;
        });
    }

    /**
     * Delete a folder and unassign every chat that referenced it.
     * Returns false when the folder does not exist.
     */
    public function deleteFolder(string $user, string $name): bool {
        return $this->withUserLock($user, function () use ($user, $name): bool {
            unset($this->sqlReadModes[$user]);
            $sqlBacked = $this->sqlReadsEnabled($user);
            $folders = $this->foldersLocked($user);
            $kept = array_values(array_filter($folders, static fn($f) => ($f['name'] ?? '') !== $name));
            if (count($kept) === count($folders)) {
                return false;
            }
            $previousFolders = $folders;
            $this->writeFoldersLocked($user, $kept);
            if ($sqlBacked) {
                try {
                    $this->sqlChats->reassignFolder($user, $name, '');
                } catch (\Throwable $e) {
                    try { $this->writeFoldersLocked($user, $previousFolders); }
                    catch (\Throwable $rollbackError) {
                        $this->logger->error('eva_ai: folder deletion rollback failed', ['user' => $user]);
                    }
                    throw $e;
                }
                unset($this->chatSnapshots[$user]);
                return true;
            }
            $all = $this->read($user);
            foreach ($all as &$chat) {
                if (($chat['folder'] ?? '') === $name) {
                    $chat['folder'] = '';
                }
            }
            unset($chat);
            $this->write($user, $all);
            return true;
        });
    }

    /** Set or clear a folder's accent color (hex RGB). */
    public function setFolderColor(string $user, string $name, ?string $color): bool {
        return $this->withUserLock($user, function () use ($user, $name, $color): bool {
            $folders = $this->foldersLocked($user);
            $found = false;
            foreach ($folders as &$folder) {
                if (($folder['name'] ?? '') !== $name) continue;
                if ($color === null || $color === '') {
                    unset($folder['color']);
                } elseif (preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                    $folder['color'] = strtoupper($color);
                } else {
                    return false;
                }
                $found = true;
                break;
            }
            unset($folder);
            if ($found) $this->writeFoldersLocked($user, $folders);
            return $found;
        });
    }

    /** @return list<string> */
    private function normalizeTags(mixed $tags): array {
        if (is_string($tags)) $tags = preg_split('/[,;\\n]+/', $tags) ?: [];
        if (!is_array($tags)) return [];
        $clean = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) continue;
            $tag = mb_substr(trim(preg_replace('/\\s+/', ' ', $tag) ?? ''), 0, 32);
            if ($tag === '') continue;
            $key = mb_strtolower($tag);
            if (!isset($clean[$key]) && count($clean) < 20) $clean[$key] = $tag;
        }
        return array_values($clean);
    }

    /**
     * All folders of the user, sorted by name.
     *
     * @return list<array{name:string,created:int,color?:string}>
     */
    public function listFolders(string $user): array {
        return $this->withUserLock($user, function () use ($user): array {
            $folders = $this->foldersLocked($user);
            usort($folders, static fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
            return $folders;
        }, ILockingProvider::LOCK_SHARED);
    }

    /** Folder names already sorted (used inside the user lock). */
    private function folderNamesLocked(string $user): array {
        return array_values(array_map(
            static fn($f) => (string)($f['name'] ?? ''),
            $this->foldersLocked($user)
        ));
    }

    /**
     * The folder registry lives next to chats.json so the two can be read and
     * written atomically under the same per-user lock (Issue #87).
     *
     * @return list<array{name:string,created:int}>
     */
    private function foldersLocked(string $user): array {
        try {
            $raw = $this->foldersFile($user)->getContent();
        } catch (NotFoundException $e) {
            return [];
        } catch (\Throwable $e) {
            $this->logger->warning('eva_ai: folder registry unreadable', ['exception' => $e->getMessage()]);
            throw $e;
        }
        return $this->decodeStoredList($raw, 'folder registry');
    }

    private function writeFoldersLocked(string $user, array $folders): void {
        $this->foldersFile($user)->putContent(
            json_encode($folders, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }

    private function foldersFile(string $user): \OCP\Files\SimpleFS\ISimpleFile {
        $uidFolder = $this->userFolderFor($user);
        if (!$uidFolder->fileExists('folders.json')) {
            $uidFolder->newFile('folders.json', '[]');
        }
        return $uidFolder->getFile('folders.json');
    }

    private function clipFolderName(string $name): string {
        $clean = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if (mb_strlen($clean) > 60) {
            $clean = mb_substr($clean, 0, 60) . '…';
        }
        // A folder name is user data, so it is stored as given. An empty name
        // used to be replaced with the German word "Unbenannt", which every user
        // then saw regardless of their language; each client now shows its own
        // translated placeholder for an empty name (issue #190).
        return $clean;
    }

    /**
     * The user's chat namespace folder (shared by chats.json and folders.json).
     */
    private function userFolderFor(string $user): \OCP\Files\SimpleFS\ISimpleFolder {
        $appdata = $this->appDataFactory->get('eva_ai');
        try {
            $chats = $appdata->getFolder('chats');
        } catch (NotFoundException $e) {
            $chats = $appdata->newFolder('chats');
        }
        $this->copyLegacyChatData($chats);
        return $this->folderFor($chats, $user);
    }

    /**
     * Append (or replace) a chat message.
     *
     * A pending tool confirmation (Issue #185) is persisted on the assistant
     * message so a page reload can rebuild the inline confirmation panel.
     * Saving another assistant message whose predecessor is an unresolved
     * pending confirmation replaces that placeholder instead of appending a
     * duplicate — that is how the confirmed answer is persisted.
     */
    public function append(string $user, string $id, string $role, string $text, array $followups = [], ?int $regenerateRev = null, ?array $confirmation = null, array $tools = [], ?string $model = null): void {
        if ($role !== 'user' && $role !== 'assistant') {
            return;
        }
        $this->tracedStore('chat.store', fn () => $this->withChatAwareLock($user, $id, function () use ($user, $id, $role, $text, $followups, $regenerateRev, $confirmation, $tools, $model): void {
            if ($this->sqlReadsEnabled($user)) {
                $chat = $this->sqlChats->chat($user, $id);
                if ($chat === null) return;
                $previous = $chat;
                $this->appendToChat($chat, $role, $text, $followups, $regenerateRev, $confirmation, $tools, $model);
                $this->sqlChats->syncChats($user, [$previous], [$chat]);
                $this->replaceCachedChat($user, $chat);
                return;
            }
            $all = $this->read($user);
            foreach ($all as &$chat) {
                if (($chat['id'] ?? '') === $id) {
                    $this->appendToChat($chat, $role, $text, $followups, $regenerateRev, $confirmation, $tools, $model);
                    break;
                }
            }
            unset($chat);
            $this->write($user, $all);
        }));
    }

    /** Both messages and the receipt share one protected encrypted-file write. */
    public function appendTurn(string $user, string $id, \OCA\EvaAi\Dto\ChatTurnRequest $turn): array {
        return $this->tracedStore('chat.store', fn () => $this->withChatAwareLock($user, $id, function () use ($user, $id, $turn): array {
            if ($this->sqlReadsEnabled($user)) {
                $chat = $this->sqlChats->chat($user, $id);
                if ($chat === null) return ['error' => 'not_found'];
                $fingerprint = $turn->fingerprint();
                $receipt = $chat['turnReceipts'][$turn->requestId] ?? null;
                if ($receipt !== null) {
                    return is_string($receipt) && hash_equals($receipt, $fingerprint)
                        ? ['ok' => true, 'rev' => (int)($chat['rev'] ?? 0)]
                        : ['error' => 'conflict'];
                }
                if ((int)($chat['rev'] ?? 0) !== $turn->expectedRev) return ['error' => 'conflict'];
                $previous = $chat;
                $this->appendToChat($chat, 'user', $turn->question->text);
                $answer = $turn->answer;
                $this->appendToChat($chat, 'assistant', $answer->text, $answer->followups, null, $answer->confirmation, $answer->tools, $answer->model);
                $chat['turnReceipts'][$turn->requestId] = $fingerprint;
                $chat['turnReceipts'] = array_slice($chat['turnReceipts'], -100, null, true);
                $this->sqlChats->syncChats($user, [$previous], [$chat]);
                $this->replaceCachedChat($user, $chat);
                return ['ok' => true, 'rev' => (int)$chat['rev']];
            }
            $all = $this->read($user);
            foreach ($all as &$chat) {
                if (($chat['id'] ?? '') !== $id) continue;
                $fingerprint = $turn->fingerprint();
                $receipt = $chat['turnReceipts'][$turn->requestId] ?? null;
                if ($receipt !== null) {
                    return is_string($receipt) && hash_equals($receipt, $fingerprint)
                        ? ['ok' => true, 'rev' => (int)($chat['rev'] ?? 0)]
                        : ['error' => 'conflict'];
                }
                if ((int)($chat['rev'] ?? 0) !== $turn->expectedRev) return ['error' => 'conflict'];
                $this->appendToChat($chat, 'user', $turn->question->text);
                $answer = $turn->answer;
                $this->appendToChat($chat, 'assistant', $answer->text, $answer->followups, null, $answer->confirmation, $answer->tools, $answer->model);
                $chat['turnReceipts'][$turn->requestId] = $fingerprint;
                // The revision guard rejects old retries even after receipt eviction.
                $chat['turnReceipts'] = array_slice($chat['turnReceipts'], -100, null, true);
                $rev = (int)$chat['rev'];
                unset($chat);
                $this->write($user, $all);
                return ['ok' => true, 'rev' => $rev];
            }
            return ['error' => 'not_found'];
        }));
    }

    /** Mutates only the in-memory chat; the caller owns the user lock and write. */
    private function appendToChat(array &$chat, string $role, string $text, array $followups = [], ?int $regenerateRev = null, ?array $confirmation = null, array $tools = [], ?string $model = null): void {
        $message = ['role' => $role, 'text' => $text, 'createdAt' => time()];
        if ($role === 'assistant' && is_string($model) && trim($model) !== '') {
            $message['model'] = mb_substr(trim($model), 0, 128);
        }
        // Follow-up suggestions belong to assistant messages and
        // must survive a reload so the chips stay usable.
        if ($role === 'assistant' && $followups !== []) {
            $message['followups'] = array_values(array_slice(array_filter($followups, 'is_string'), 0, 3));
        }
        if ($role === 'assistant' && is_array($confirmation)) {
            $message['confirmation'] = $this->normalizeConfirmation($confirmation);
        }
        if ($role === 'assistant' && $tools !== []) {
            $message['tools'] = $this->normalizeToolTrace($tools);
        }
        $pending = $chat['regenerate'] ?? null;
        if ($regenerateRev !== null && (!is_array($pending) || (int)($pending['rev'] ?? -1) !== $regenerateRev)) {
            throw new ChatStoreConflictException('Chat history changed. Reload before saving another answer.');
        }
        if ($regenerateRev !== null && is_array($pending)
            && (int)($pending['rev'] ?? -1) === $regenerateRev) {
            // Regeneration succeeded: commit the deferred
            // truncation and the optional user-text edit atomically
            // with the new answer. A failed model call never
            // touched the stored history (Issue #182).
            $pendingIndex = (int)($pending['messageIndex'] ?? -1);
            if ($pendingIndex >= 0 && $pendingIndex < count($chat['messages'])) {
                if (($pending['newText'] ?? null) !== null) {
                    $chat['messages'][$pendingIndex]['text'] = (string)$pending['newText'];
                }
                $chat['messages'] = array_slice($chat['messages'], 0, $pendingIndex + 1);
            }
            unset($chat['regenerate']);
        } elseif (is_array($pending)) {
            // A plain append supersedes a pending regeneration: the
            // stored messages were never truncated, so the marker is
            // dropped and a late regenerate answer can no longer
            // truncate this newer message.
            unset($chat['regenerate']);
        }
        // An unresolved pending confirmation placeholder is replaced
        // by the confirmed answer instead of being duplicated, so
        // approving after a reload persists exactly one answer
        // (Issue #185).
        $replaceIndex = -1;
        if ($role === 'assistant') {
            for ($i = count($chat['messages']) - 1; $i >= 0; $i--) {
                $stored = $chat['messages'][$i];
                if (($stored['role'] ?? '') === 'assistant'
                    && isset($stored['confirmation'])
                    && empty($stored['confirmation']['resolved'])) {
                    $replaceIndex = $i;
                    break;
                }
            }
        }
        if ($replaceIndex >= 0) {
            $chat['messages'][$replaceIndex] = $message;
        } else {
            $chat['messages'][] = $message;
        }
        $chat['updated'] = time();
        $chat['rev'] = (int)($chat['rev'] ?? 0) + 1;
        $messageCount = count($chat['messages']);
        if ($messageCount > self::MAX_MESSAGES) {
            $dropped = $messageCount - self::MAX_MESSAGES;
            $chat['messages'] = array_slice($chat['messages'], -self::MAX_MESSAGES);
            // Keep a durable counter so truncation is never silent.
            $chat['trimmed'] = (int)($chat['trimmed'] ?? 0) + $dropped;
        }
        $storedTitle = $chat['title'] ?? '';
        if (isset($chat['messages'][0]['text'])
            && ($storedTitle === '' || str_starts_with($storedTitle, 'Neuer Chat'))) {
            $chat['title'] = $this->clipTitle((string)$chat['messages'][0]['text']);
        }
    }

    /**
     * Truncate a chat's messages after the given 0-based index (inclusive).
     * Messages at and after $fromIndex are removed.
     */
    /**
     * Begin a regenerate or edit (Issue #182): validate the target user
     * message and record a pending regeneration token. The chat is NOT
     * truncated here — the truncation and optional user-text edit are
     * committed atomically by append() once the new assistant answer is
     * persisted, so a failed model call leaves the stored history intact.
     *
     * $expectedRev is the revision the client loaded; when it does not match
     * the stored revision the chat was modified elsewhere and the request is
     * rejected (conflict). A pending regeneration from the same base revision
     * (a retry after a failed stream) is allowed to replace the marker.
     *
     * @return array{ok:true,rev:int,messageIndex:int,targetText:string}|array{ok:false,error:string}
     */
    public function beginRegenerate(string $user, string $id, int $messageIndex, ?string $newText, ?int $expectedRev): array {
        return $this->withChatAwareLock($user, $id, function () use ($user, $id, $messageIndex, $newText, $expectedRev): array {
            if ($this->sqlReadsEnabled($user)) {
                $result = $this->sqlChats->beginRegenerate($user, $id, $messageIndex, $newText, $expectedRev);
                unset($this->chatSnapshots[$user]);
                return $result;
            }
            $all = $this->read($user);
            foreach ($all as &$chat) {
                if (($chat['id'] ?? '') !== $id) {
                    continue;
                }
                $messages = $chat['messages'] ?? [];
                $currentRev = (int)($chat['rev'] ?? 0);
                $validTarget = $messageIndex >= 0 && $messageIndex < count($messages)
                    && ($messages[$messageIndex]['role'] ?? '') === 'user'
                    && ($newText === null || trim($newText) !== '')
                    && ($newText !== null || trim((string)($messages[$messageIndex]['text'] ?? '')) !== '');
                if (!$validTarget) {
                    return ['ok' => false, 'error' => 'invalid'];
                }
                $pending = $chat['regenerate'] ?? null;
                if (is_array($pending)) {
                    // A regeneration is already pending. The same client (same
                    // base revision, or its freshly read current revision) may retry
                    // after a failed stream; other revisions are rejected.
                    if ($expectedRev === null || ((int)($pending['baseRev'] ?? -1) !== $expectedRev && $currentRev !== $expectedRev)) {
                        return ['ok' => false, 'error' => 'conflict'];
                    }
                } elseif ($expectedRev !== null && $currentRev !== $expectedRev) {
                    return ['ok' => false, 'error' => 'conflict'];
                }
                $rev = $currentRev + 1;
                // On a retry the base revision stays the original one: the
                // retrying client still validates against the state it loaded,
                // not against the revision the failed attempt bumped.
                $baseRev = is_array($pending) ? (int)($pending['baseRev'] ?? $currentRev) : $currentRev;
                $chat['regenerate'] = [
                    'messageIndex' => $messageIndex,
                    'newText' => $newText,
                    'rev' => $rev,
                    'baseRev' => $baseRev,
                ];
                $chat['rev'] = $rev;
                $chat['updated'] = time();
                unset($chat);
                $this->write($user, $all);
                return [
                    'ok' => true,
                    'rev' => $rev,
                    'messageIndex' => $messageIndex,
                    'targetText' => $newText ?? (string)($messages[$messageIndex]['text'] ?? ''),
                ];
            }
            return ['ok' => false, 'error' => 'not_found'];
        });
    }

    public function truncateAfter(string $user, string $id, int $fromIndex): void {
        $this->withChatAwareLock($user, $id, function () use ($user, $id, $fromIndex): void {
            if ($this->sqlReadsEnabled($user)) {
                $this->sqlChats->truncateAfter($user, $id, $fromIndex);
                unset($this->chatSnapshots[$user]);
                return;
            }
            $all = $this->read($user);
            foreach ($all as &$chat) {
                if (($chat['id'] ?? '') === $id) {
                    if ($fromIndex >= 0 && $fromIndex < count($chat['messages'])) {
                        $chat['messages'] = array_slice($chat['messages'], 0, $fromIndex);
                        $chat['updated'] = time();
                        $chat['rev'] = (int)($chat['rev'] ?? 0) + 1;
                    }
                    break;
                }
            }
            unset($chat);
            $this->write($user, $all);
        });
    }

    /**
     * Replace the text of a message at the given 0-based index.
     */
    public function replaceMessage(string $user, string $id, int $index, string $newText): void {
        $this->withChatAwareLock($user, $id, function () use ($user, $id, $index, $newText): void {
            if ($this->sqlReadsEnabled($user)) {
                $this->sqlChats->replaceMessage($user, $id, $index, $newText);
                unset($this->chatSnapshots[$user]);
                return;
            }
            $all = $this->read($user);
            foreach ($all as &$chat) {
                if (($chat['id'] ?? '') === $id) {
                    if (isset($chat['messages'][$index])) {
                        $chat['messages'][$index]['text'] = $newText;
                        $chat['updated'] = time();
                        $chat['rev'] = (int)($chat['rev'] ?? 0) + 1;
                    }
                    break;
                }
            }
            unset($chat);
            $this->write($user, $all);
        });
    }

    /**
     * Get a specific chat by ID.
     *
     * @return array{id:string,title:string,created:int,updated:int,messages:list<array{role:string,text:string}>}|null
     */
    public function getChat(string $user, string $id): ?array {
        return $this->get($user, $id);
    }

    /** @return list<array{id:string,title:string,created:int,updated:int,messages:list<array{role:string,text:string}>}> */
    private function read(string $user): array {
        if ($this->sqlReadsEnabled($user)) {
            try {
                $chats = $this->sqlChats->allChats($user);
                $this->chatSnapshots[$user] = $chats;
                return $chats;
            } catch (\Throwable $e) {
                $this->logger->error('eva_ai: SQL chat store failed', ['user' => $user]);
                throw $e;
            }
        }
        try {
            $raw = $this->rootFor($user)->getContent();
        } catch (NotFoundException $e) {
            $this->chatSnapshots[$user] = [];
            return [];
        } catch (NotPermittedException $e) {
            $this->logger->warning('eva_ai: chat folder not readable (permissions?)', ['user' => $user]);
            throw $e;
        }
        $this->rawSnapshots[$user] = $raw;
        try {
            $chats = $this->decodeStoredList($raw, 'chat data');
            $this->chatSnapshots[$user] = $chats;
            if ($chats === [] && $this->sqlChats !== null) {
                try {
                    $state = $this->sqlChats->migrationState($user);
                    if ($state === null && $this->sqlChats->chatCount($user) === 0) {
                        $this->sqlChats->saveMigrationState($user, 'complete', null, hash('sha256', $raw));
                        $this->sqlChats->setSqlReadsEnabled($user, true);
                        $this->sqlReadModes[$user] = true;
                    }
                } catch (\Throwable) {
                    // A fresh account can still use AppData if SQL setup is unavailable.
                }
            }
            return $chats;
        } catch (\RuntimeException $error) {
            // Recover the last complete payload when a worker was killed
            // while replacing chats.json. The corrupt live file remains in
            // place for the explicit repair command to inspect.
            try {
                $backup = $this->userFolderFor($user)->getFile('chats.json.backup')->getContent();
                $recovered = $this->decodeStoredList($backup, 'chat backup');
                $this->chatSnapshots[$user] = $recovered;
                $this->logger->warning('eva_ai: recovered chats from backup after corrupt write', ['user' => $user]);
                return $recovered;
            } catch (\Throwable) {
                throw $error;
            }
        }
    }

    /** @return list<array<string,mixed>> */
    private function listFromSql(string $user, ?string $search, bool $includeArchived): array {
        $needle = $search !== null ? mb_strtolower(trim($search)) : '';
        $out = [];
        $beforeUpdated = null;
        $beforeChatId = null;
        do {
            $page = $this->sqlChats->metadataPage($user, 100, $beforeUpdated, $beforeChatId);
            foreach ($page as $record) {
                $chat = $record['metadata'];
                $chat['id'] = $record['id'];
                $chat['created'] = $record['created'];
                $chat['updated'] = $record['updated'];
                if (!$includeArchived && !empty($chat['archived'])) continue;
                $entry = [
                    'id' => $record['id'], 'title' => $this->displayTitle($chat),
                    'created' => $record['created'], 'updated' => $record['updated'],
                    'count' => $record['count'], 'trimmed' => (int)($chat['trimmed'] ?? 0),
                    'pinned' => !empty($chat['pinned']), 'folder' => (string)($chat['folder'] ?? ''),
                    'tags' => $this->normalizeTags($chat['tags'] ?? []), 'archived' => !empty($chat['archived']),
                    'scopePath' => (string)($chat['scopePath'] ?? ''),
                    'instructions' => (string)($chat['instructions'] ?? ''), 'persona' => (string)($chat['persona'] ?? ''),
                ];
                if ($needle !== '') {
                    $snippet = null;
                    $matchCount = 0;
                    foreach ($this->sqlChats->messages($user, $record['id']) as $message) {
                        $text = (string)($message['text'] ?? '');
                        if ($text === '' || mb_stripos($text, $needle) === false) continue;
                        $matchCount++;
                        if ($snippet === null) $snippet = $this->snippetAround($text, $needle);
                    }
                    if (mb_strpos(mb_strtolower($entry['title']), $needle) === false && $matchCount === 0) continue;
                    if ($matchCount > 0) { $entry['snippet'] = $snippet ?? ''; $entry['matchCount'] = $matchCount; }
                }
                $out[] = $entry;
            }
            if ($page !== []) {
                $last = $page[count($page) - 1];
                $beforeUpdated = $last['updated'];
                $beforeChatId = $last['id'];
            }
        } while (count($page) === 100);

        usort($out, static fn($a, $b) => ($b['pinned'] <=> $a['pinned']) ?: ($b['updated'] <=> $a['updated']));
        return $out;
    }

    private function sqlReadsEnabled(string $user): bool {
        if (array_key_exists($user, $this->sqlReadModes)) return $this->sqlReadModes[$user];
        return $this->sqlReadModes[$user] = $this->sqlChats?->sqlReadsEnabled($user) ?? false;
    }

    private function replaceCachedChat(string $user, array $updated): void {
        if (!isset($this->chatSnapshots[$user])) return;
        foreach ($this->chatSnapshots[$user] as &$chat) {
            if (($chat['id'] ?? null) === ($updated['id'] ?? null)) { $chat = $updated; break; }
        }
        unset($chat);
    }

    private function decodeStoredList(string $raw, string $label): array {
        if (str_starts_with($raw, "EVA-CHAT-1\n")) {
            if ($this->crypto === null) {
                throw new \RuntimeException('Encrypted EVA ' . $label . ' cannot be opened because Nextcloud crypto is unavailable.');
            }
            try {
                $raw = $this->crypto->decrypt(substr($raw, strlen("EVA-CHAT-1\n")));
            } catch (\Throwable $e) {
                throw new \RuntimeException('Encrypted EVA ' . $label . ' could not be decrypted; stored data was preserved.', 0, $e);
            }
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Invalid EVA ' . $label . '; stored data was preserved.', 0, $e);
        }
        if (!str_starts_with(ltrim($raw), '[') || !is_array($data) || !array_is_list($data)
            || count(array_filter($data, 'is_array')) !== count($data)) {
            throw new \RuntimeException('Invalid EVA ' . $label . '; stored data was preserved.');
        }
        foreach ($data as &$chat) {
            if (!isset($chat['messages']) || !is_array($chat['messages'])) continue;
            foreach ($chat['messages'] as &$message) {
                if (is_array($message)) unset($message['reactions']);
            }
            unset($message);
        }
        unset($chat);
        return $data;
    }

    private function write(string $user, array $data, bool $forceAppData = false): void {
        try {
            $previous = $this->chatSnapshots[$user] ?? [];
            if (!$forceAppData && $this->sqlReadsEnabled($user)) {
                try {
                    $this->sqlChats->syncChats($user, $previous, $data);
                    $this->chatSnapshots[$user] = $data;
                    return;
                } catch (\Throwable $mirrorError) {
                    $this->logger->error('eva_ai: primary SQL chat write failed', ['user' => $user]);
                    throw $mirrorError;
                }
            }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if ($this->crypto !== null) {
                $json = "EVA-CHAT-1\n" . $this->crypto->encrypt($json);
            }
            $root = $this->rootFor($user);
            // SimpleFS does not expose an atomic rename operation. Keep the
            // last valid payload beside the live file before replacing it so a
            // worker kill during putContent() cannot permanently destroy the
            // conversation (Issue #389).
            try {
                $previousRaw = $this->rawSnapshots[$user] ?? '';
                if ($previousRaw === '') {
                    try { $previousRaw = $root->getContent(); } catch (NotFoundException) {}
                }
                if ($previousRaw !== '') {
                    $folder = $this->userFolderFor($user);
                    $backupName = 'chats.json.backup';
                    if ($folder->fileExists($backupName)) {
                        $folder->getFile($backupName)->putContent($previousRaw);
                    } else {
                        $folder->newFile($backupName, $previousRaw);
                    }
                }
            } catch (\Throwable $backupError) {
                $this->logger->debug('eva_ai: chat backup could not be updated', ['exception' => $backupError->getMessage()]);
            }
            $root->putContent($json);
            if ($this->sqlChats !== null) {
                try {
                    $this->sqlChats->syncChats($user, $previous, $data);
                    $state = $this->sqlChats->migrationState($user);
                    if (($state['state'] ?? '') === 'complete') {
                        $this->sqlChats->saveMigrationState($user, 'complete', is_string($state['cursor'] ?? null) ? $state['cursor'] : null, hash('sha256', $json));
                    }
                } catch (\Throwable $mirrorError) {
                    try {
                        $this->sqlChats->saveMigrationState($user, 'failed', null, hash('sha256', $json), 'sql_mirror_failed');
                    } catch (\Throwable) {
                        // The AppData source remains valid even if SQL is unavailable.
                    }
                    $this->logger->warning('eva_ai: SQL chat mirror failed; AppData remains authoritative', ['user' => $user]);
                }
            }
            $this->chatSnapshots[$user] = $data;
            $this->rawSnapshots[$user] = $json;
        } catch (\Throwable $e) {
            $this->logger->error('eva_ai: chat save failed - chats may disappear after reload', [
                'user' => $user,
                'exception' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Admin recovery path for a corrupt chats.json (Issue #184). The corrupt
     * file is preserved (the #173 fail-safe) and never silently overwritten:
     * with $apply=false this only reports what a repair would do, with
     * $apply=true the damaged file is backed up first and a minimal valid
     * store (keeping every parseable chat) is written.
     *
     * @return array{status:string,backup:?string,kept:int,message:string}
     */
    public function repairStore(string $user, bool $apply = false): array {
        return $this->withUserLock($user, function () use ($user, $apply): array {
            $raw = $this->rootFor($user)->getContent();
            try {
                $this->decodeStoredList($raw, 'chat data');
                return ['status' => 'ok', 'backup' => null, 'kept' => count($this->read($user)), 'message' => 'Chat storage is valid, nothing to repair.'];
            } catch (\RuntimeException $e) {
                // Fall through: the stored data is corrupt and preserved.
            }
            $decoded = json_decode($raw, true);
            $kept = [];
            if (is_array($decoded)) {
                $candidates = array_is_list($decoded) ? $decoded : [$decoded];
                foreach ($candidates as $candidate) {
                    if (is_array($candidate) && is_string($candidate['id'] ?? null) && $candidate['id'] !== '') {
                        $kept[] = $candidate;
                    }
                }
            }
            if (!$apply) {
                return [
                    'status' => 'corrupt',
                    'backup' => null,
                    'kept' => count($kept),
                    'message' => 'Corrupt chat storage detected: would back up the file and reconstruct the store keeping ' . count($kept) . ' parseable chat(s). Re-run with --yes to apply.',
                ];
            }
            $backupName = 'chats.json.corrupt-' . date('Ymd-His');
            $folder = $this->userFolderFor($user);
            if (!$folder->fileExists($backupName)) {
                $folder->newFile($backupName, $raw);
            }
            $this->rootFor($user)->putContent(json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return [
                'status' => 'repaired',
                'backup' => $backupName,
                'kept' => count($kept),
                'message' => 'Repaired chat storage: backup written as ' . $backupName . ', store reconstructed keeping ' . count($kept) . ' parseable chat(s).',
            ];
        });
    }

    // How often and how long to wait for user or conversation locks before giving up.
    // Page loads fire several chat reads in parallel; Nextcloud's lock
    // acquisition is non-blocking, so without retries a short write would make
    // every read fail instantly. Legacy AppData reads can fall back to a valid
    // lock-free snapshot; SQL chat reads require per-conversation coordination.
    // Writes retry longer because serializing them is a correctness requirement.
    private const LOCK_RETRY_ATTEMPTS_EXCLUSIVE = 6;
    // Chat history reads frequently overlap the final turn receipt write. Give
    // short Nextcloud lock collisions enough time to clear before returning a
    // transient 503 to the browser.
    private const LOCK_RETRY_ATTEMPTS_SHARED = 6;
    private const LOCK_RETRY_BASE_USLEEP = 100000; // 100 ms, growing per attempt
    /**
     * How long contention may take before a mutation is reported as busy.
     *
     * Nextcloud's locking provider expires a lock after its own timeout, which
     * is a constructor setting of `DBLockingProvider` (3600 s) and cannot be
     * lowered per call. The retries therefore stay short and the failure is
     * reported with enough detail to identify a stuck lock (issue #193).
     */
    private const LOCK_CONTENTION_WARN_MS = 2500;

    /**
     * Use per-conversation coordination after SQL becomes authoritative.
     * AppData operations keep the original per-user lock because they rewrite
     * one aggregate JSON file. SQL conversations are independent rows, so they
     * share the user lock only in reader mode (fencing whole-user migration or
     * maintenance) and take a second lock scoped to their own conversation.
     */
    /** Emit a bounded native diagnostics span around a chat-store write when a trace is active. */
    private function tracedStore(string $name, callable $operation): mixed {
        return $this->traceContext === null ? $operation() : $this->traceContext->span($name, $operation);
    }

    private function withChatAwareLock(string $user, string $chatId, callable $operation, int $mode = ILockingProvider::LOCK_EXCLUSIVE): mixed {
        if (!$this->sqlReadsEnabled($user)) {
            return $this->withUserLock($user, function () use ($user, $operation): mixed {
                // A migration can switch the backend between the initial
                // check and acquisition of the user fence. Re-read only after
                // acquiring that fence so the operation uses its current mode.
                unset($this->sqlReadModes[$user]);
                return $operation();
            }, $mode);
        }

        $modeChanged = false;
        $result = $this->withChatLock($user, $chatId, function () use ($user, $operation, &$modeChanged): mixed {
            // Shared user fencing prevents a cutover while this fresh check
            // and the per-chat operation are in progress.
            unset($this->sqlReadModes[$user]);
            if (!$this->sqlReadsEnabled($user)) {
                $modeChanged = true;
                return null;
            }
            return $operation();
        }, $mode);
        if (!$modeChanged) return $result;

        // SQL was disabled while this request waited for the shared fence.
        // Release it before falling back to the AppData-wide lock; lock modes
        // are never upgraded in place.
        return $this->withUserLock($user, function () use ($user, $operation): mixed {
            unset($this->sqlReadModes[$user]);
            return $operation();
        }, $mode);
    }

    /** Different SQL-backed conversations may be read or written concurrently. */
    private function withChatLock(string $user, string $chatId, callable $operation, int $mode): mixed {
        $userLockPath = 'eva_ai/chat/' . $this->namespaceFor($user);
        $conversationLockPath = $this->conversationLockPath($user, $chatId);
        $userAcquired = false;
        $conversationAcquired = false;
        try {
            // Whole-user AppData and migration operations take an exclusive
            // lock on this path, so this shared lock fences their snapshots.
            $this->acquireRequiredChatLock($user, $userLockPath, ILockingProvider::LOCK_SHARED);
            $userAcquired = true;
            $this->acquireRequiredChatLock($user, $conversationLockPath, $mode);
            $conversationAcquired = true;
            return $operation();
        } finally {
            if ($conversationAcquired) {
                try { $this->lockingProvider->releaseLock($conversationLockPath, $mode); }
                catch (\Throwable) { /* Expired locks must not mask the operation result. */ }
            }
            if ($userAcquired) {
                try { $this->lockingProvider->releaseLock($userLockPath, ILockingProvider::LOCK_SHARED); }
                catch (\Throwable) { /* Expired locks must not mask the operation result. */ }
            }
        }
    }

    /** Unlike AppData reads, SQL-backed chat reads and writes never continue without coordination. */
    private function acquireRequiredChatLock(string $user, string $lockPath, int $mode): void {
        $attempts = $mode === ILockingProvider::LOCK_SHARED
            ? self::LOCK_RETRY_ATTEMPTS_SHARED
            : self::LOCK_RETRY_ATTEMPTS_EXCLUSIVE;
        $started = hrtime(true);
        $acquired = false;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            try {
                $this->lockingProvider->acquireLock($lockPath, $mode);
                $acquired = true;
                break;
            } catch (\Throwable $error) {
                if ($attempt < $attempts - 1) {
                    usleep(self::LOCK_RETRY_BASE_USLEEP * ($attempt + 1));
                } else {
                    $this->logger->warning('eva_ai: SQL chat lock could not be acquired', [
                        'user' => $user,
                        'mode' => $mode === ILockingProvider::LOCK_SHARED ? 'shared' : 'exclusive',
                        'exception' => $error->getMessage(),
                    ]);
                }
            }
        }
        if (!$acquired) {
            $this->logContention($user, $lockPath, $mode, $attempts, $started);
            throw new ChatStoreBusyException('Chat storage is busy (another request is writing it). Please try again.');
        }
        if ($attempt > 0) {
            $waitedMs = max(1, (int)ceil((hrtime(true) - $started) / 1_000_000));
            $this->usageMetrics?->recordChatStoreLockWait(
                $user,
                $mode === ILockingProvider::LOCK_SHARED ? 'shared' : 'exclusive',
                'acquired',
                $waitedMs,
            );
        }
    }

    /**
     * Serialize aggregate AppData reads and mutations for one user across the
     * whole cluster. A node-local flock() in the temp directory let two app
     * servers race on the same chats.json, silently losing updates on clustered
     * deployments (Issue #78). Nextcloud's locking provider coordinates via a
     * shared backend (database or distributed cache), so the read-modify-write
     * of one user's legacy chat file is atomic on every node. SQL-authoritative
     * single-chat operations use withChatLock() and share this user lock only
     * in reader mode, allowing independent conversations to proceed together.
     *
     * $mode distinguishes reads (LOCK_SHARED) from mutations (LOCK_EXCLUSIVE):
     * several parallel reads may run at the same time, so the chat list,
     * stats and folders on one page load no longer trip over each other.
     * When the lock stays unavailable (a crashed request can hold it until
     * the backend TTL expires), reads degrade to a lock-free read that is
     * served only when the stored JSON is intact - a torn read during an
     * active write reports busy instead of corrupting or 500-ing. Mutations
     * never run unlocked and surface a busy error instead.
     */
    private function withUserLock(string $user, callable $operation, int $mode = ILockingProvider::LOCK_EXCLUSIVE): mixed {
        $lockPath = 'eva_ai/chat/' . $this->namespaceFor($user);
        $attempts = $mode === ILockingProvider::LOCK_SHARED
            ? self::LOCK_RETRY_ATTEMPTS_SHARED
            : self::LOCK_RETRY_ATTEMPTS_EXCLUSIVE;
        $acquired = false;
        $started = hrtime(true);
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            try {
                $this->lockingProvider->acquireLock($lockPath, $mode);
                $acquired = true;
                break;
            } catch (\Throwable $e) {
                if ($attempt < $attempts - 1) {
                    // Backoff: short collisions (a concurrent write) resolve
                    // within a few hundred milliseconds.
                    usleep(self::LOCK_RETRY_BASE_USLEEP * ($attempt + 1));
                    continue;
                }
                $this->logger->warning('eva_ai: chat lock could not be acquired', [
                    'user' => $user,
                    'mode' => $mode === ILockingProvider::LOCK_SHARED ? 'shared' : 'exclusive',
                    'exception' => $e->getMessage(),
                ]);
            }
        }
        if ($acquired) {
            $waitedMs = max(0, (int)ceil((hrtime(true) - $started) / 1_000_000));
            try {
                return $operation();
            } finally {
                try {
                    $this->lockingProvider->releaseLock($lockPath, $mode);
                } catch (\Throwable $e) {
                    // A lock that was already released (e.g. expired TTL on a
                    // crashed node) must not mask the operation's own result.
                }
				if ($attempt > 0) {
					$this->usageMetrics?->recordChatStoreLockWait(
						$user,
						$mode === ILockingProvider::LOCK_SHARED ? 'shared' : 'exclusive',
						'acquired',
						$waitedMs,
					);
				}
            }
        }
        if ($mode === ILockingProvider::LOCK_SHARED) {
            // Reads never mutate the store: serve the current file whenever it
            // is intact. A read racing an active write can only fail JSON
            // decoding, which is reported as busy - never as a hard error.
			$waitedMs = max(1, (int)ceil((hrtime(true) - $started) / 1_000_000));
            try {
                $value = $operation();
				$this->usageMetrics?->recordChatStoreLockWait($user, 'shared', 'degraded_read', $waitedMs);
				return $value;
            } catch (\Throwable $e) {
				$this->usageMetrics?->recordChatStoreLockWait($user, 'shared', 'read_failed', $waitedMs);
                $this->logger->warning('eva_ai: chat lock busy, degraded read failed', [
                    'user' => $user,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
        $this->logContention($user, $lockPath, $mode, $attempts, $started);
        throw new ChatStoreBusyException('Chat storage is busy (another request is writing it). Please try again.');
    }

    /**
     * Release the chat lock for one user, for administrator recovery (#193).
     *
     * A request that dies while holding the lock keeps it until the locking
     * provider's own timeout - 3600 s with the database provider, which is a
     * constructor setting of that provider and cannot be lowered per call. Reads
     * already degrade to a lock-free read, but a mutation stays blocked for that
     * whole hour, so an administrator needs a way out that is not "edit the lock
     * table by hand". The lock is not owner-bound, so it can be released from
     * here; the caller confirms that no request is running, and the command that
     * exposes this makes that explicit.
     *
     * @return array{path:string,was_locked:bool,released:bool}
     */
    public function clearLock(string $user, bool $force = false, ?string $chatId = null): array {
        if ($chatId !== null && ($chatId === '' || strlen($chatId) > 128)) {
            throw new \InvalidArgumentException('Invalid chat identifier.');
        }
        $lockPath = $chatId === null
            ? 'eva_ai/chat/' . $this->namespaceFor($user)
            : $this->conversationLockPath($user, $chatId);
        // Conversation reads hold shared locks; mutations hold exclusive locks.
        // The earlier recovery command only checked the user-wide lock and
        // could not release the per-conversation lock used by SQL storage.
        $modes = $chatId === null
            ? [ILockingProvider::LOCK_EXCLUSIVE]
            : [ILockingProvider::LOCK_EXCLUSIVE, ILockingProvider::LOCK_SHARED];
        $lockedModes = [];
        foreach ($modes as $mode) {
            try {
                if ($this->lockingProvider->isLocked($lockPath, $mode)) $lockedModes[] = $mode;
            } catch (\Throwable) {
                // A provider that cannot answer is reported as unlocked; never
                // clear a lock blindly unless the administrator passed force.
            }
        }
        $released = false;
        if ($force) {
            foreach ($lockedModes as $mode) {
                try {
                    if ($mode === ILockingProvider::LOCK_SHARED) {
                        // DBLockingProvider caches shared locks in-process, so a
                        // release from this recovery command would only mutate
                        // its local counter. Convert the single stale shared
                        // lock to exclusive first; conversion fails safely when
                        // another shared reader still holds the path.
                        $this->lockingProvider->changeLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE);
                        $this->lockingProvider->releaseLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE);
                    } else {
                        $this->lockingProvider->releaseLock($lockPath, $mode);
                    }
                    $released = true;
                } catch (\Throwable $e) {
                    $this->logger->warning('eva_ai: chat lock could not be released', [
                        'user' => $user,
                        'exception' => $e->getMessage(),
                    ]);
                }
            }
        }
        return ['path' => $lockPath, 'was_locked' => $lockedModes !== [], 'released' => $released];
    }

    /**
     * Return a privacy-preserving conversation lock key within Nextcloud's
     * 64-character `file_locks.key` limit. The old full user and chat hashes
     * produced a 123-character key; database-backed locking providers either
     * rejected it or truncated distinct conversations to the same key.
     */
    private function conversationLockPath(string $user, string $chatId): string {
        return 'eva_ai/chat-entry/'
            . substr(hash('sha256', $user), 0, 24)
            . '/' . substr(hash('sha256', $chatId), 0, 20);
    }

    /**
     * Record a failed lock acquisition, including whether the lock is still held.
     *
     * A held lock after every retry means another request is writing (ordinary
     * contention) or a request died holding it. Telling an administrator which
     * of the two it is decides whether they wait or clear the lock, so the age
     * of the block and the lock's current state are logged instead of only the
     * fact that the operation failed (issue #193).
     */
    private function logContention(string $user, string $lockPath, int $mode, int $attempts, int $started): void {
        $waitedMs = max(1, (int)ceil((hrtime(true) - $started) / 1_000_000));
        $modeName = $mode === ILockingProvider::LOCK_SHARED ? 'shared' : 'exclusive';
        $this->usageMetrics?->recordChatStoreLockWait($user, $modeName, 'busy', $waitedMs);
        $stillLocked = false;
        try {
            $stillLocked = $this->lockingProvider->isLocked($lockPath, $mode);
        } catch (\Throwable $e) {
            // A provider that cannot answer must not turn contention into an
            // error of its own; the busy result is reported regardless.
            $stillLocked = false;
        }
        $context = [
            'user' => $user,
            'mode' => $modeName,
            'attempts' => $attempts,
            'waited_ms' => $waitedMs,
            'still_locked' => $stillLocked,
        ];
        if ($stillLocked && $waitedMs >= self::LOCK_CONTENTION_WARN_MS) {
            // Long contention with the lock still held: either a slow writer or
            // a request that died. Nextcloud expires the lock by its own timeout
            // (3600 s by default), so name the recovery step here.
            $this->logger->error(
                'eva_ai: chat storage stayed locked; if no request is running, the lock was left behind by a failed request and expires with the locking provider timeout',
                $context
            );
            return;
        }
        $this->logger->info('eva_ai: chat lock contention', $context);
    }

    private function rootFor(string $user): \OCP\Files\SimpleFS\ISimpleFile {
        $uidFolder = $this->userFolderFor($user);
        if (!$uidFolder->fileExists('chats.json')) {
            $uidFolder->newFile('chats.json', '[]');
        }
        return $uidFolder->getFile('chats.json');
    }

    /**
     * Copy chat folders from legacy app IDs when they are still available.
     * Existing current folders always win; the old namespace is retained for
     * rollback safety and can be removed after an administrator verifies it.
     */
    private function copyLegacyChatData(ISimpleFolder $targetChats): void {
        foreach (['eva-ai', 'ragchat'] as $legacyAppId) {
            try {
                $legacyChats = $this->appDataFactory->get($legacyAppId)->getFolder('chats');
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($legacyChats->getDirectoryListing() as $legacyUserFolder) {
                try {
                    $targetUserFolder = $targetChats->getFolder($legacyUserFolder->getName());
                } catch (NotFoundException $e) {
                    try {
                        $targetUserFolder = $targetChats->newFolder($legacyUserFolder->getName());
                    } catch (\Throwable $copyError) {
                        continue;
                    }
                }
                foreach ($legacyUserFolder->getDirectoryListing() as $entry) {
                    try {
                        if (!$targetUserFolder->fileExists($entry->getName())) {
                            $targetUserFolder->newFile($entry->getName(), $entry->getContent());
                        }
                    } catch (\Throwable $copyError) {
                        $this->logger->warning('eva_ai: legacy chat copy skipped', [
                            'file' => $entry->getName(),
                            'exception' => $copyError->getMessage(),
                        ]);
                    }
                }
            }
        }
    }

    /**
     * Resolve (and lazily migrate) the per-user namespace folder.
     *
     * Prefers the SHA-256 namespace. If it does not exist yet but the legacy
     * lossy-slug folder does (data created before the fix), the legacy folder
     * is used and migrated to the hashed name so no data is lost and the
     * collision-free namespace is authoritative from now on.
     */
    private function folderFor(ISimpleFolder $chats, string $user): ISimpleFolder {
        $ns = $this->namespaceFor($user);
        try {
            return $chats->getFolder($ns);
        } catch (NotFoundException $e) {
            // No hashed folder yet - check for legacy slug data.
        }
        $legacy = $this->legacySlug($user);
        try {
            $legacyFolder = $chats->getFolder($legacy);
            // Migrate: move the legacy folder to the collision-free namespace.
            try {
                $newFolder = $chats->newFolder($ns);
                foreach ($legacyFolder->getDirectoryListing() as $entry) {
                    $newFolder->newFile($entry->getName(), $entry->getContent());
                }
                $legacyFolder->delete();
                $this->logger->info('eva_ai: migrated chat namespace', ['user' => $user, 'from' => $legacy, 'to' => $ns]);
                return $newFolder;
            } catch (\Throwable $migErr) {
                // If migration fails for any reason, keep using the legacy folder
                // so existing chats remain accessible.
                return $legacyFolder;
            }
        } catch (NotFoundException $e2) {
            // Neither exists - create the collision-free namespace.
            return $chats->newFolder($ns);
        }
    }

    /**
     * Collision-free namespace derived from the exact user ID.
     */
    private function namespaceFor(string $userId): string {
        return substr(hash('sha256', $userId), 0, 40);
    }

    /**
     * The old lossy slug (kept only for backwards-compatible migration).
     */
    private function legacySlug(string $userId): string {
        return preg_replace('/[^a-zA-Z0-9_-]/', '_', $userId) ?: 'user';
    }

    /** Build a short excerpt around the first case-insensitive match of $needle. */
    private function snippetAround(string $text, string $needle): string {
        $pos = mb_stripos($text, $needle);
        if ($pos === false) {
            return mb_substr($text, 0, self::SNIPPET_RADIUS * 2 + 20);
        }
        $start = max(0, $pos - self::SNIPPET_RADIUS);
        $length = min(mb_strlen($text), self::SNIPPET_RADIUS * 2 + mb_strlen($needle));
        $snippet = mb_substr($text, $start, $length);
        $prefix = $start > 0 ? '…' : '';
        $suffix = ($start + $length) < mb_strlen($text) ? '…' : '';
        $snippet = preg_replace('/\s+/u', ' ', $prefix . $snippet . $suffix) ?? $snippet;
        return trim($snippet);
    }

    private function clipTitle(string $title): string {
        $clean = trim(preg_replace('/\s+/', ' ', $title) ?? '');
        if (mb_strlen($clean) > self::MAX_TITLE) {
            $clean = mb_substr($clean, 0, self::MAX_TITLE) . '…';
        }
        return $clean;
    }

    /**
     * The title a client should display. Untitled chats (and legacy chats
     * with the old hardcoded German default) map to an empty string so each
     * frontend can show its own translated placeholder.
     */
    private function displayTitle(array $chat): string {
        $title = (string)($chat['title'] ?? '');
        return $title === 'Neuer Chat' ? '' : $title;
    }

    /**
     * Normalize a client-supplied confirmation payload (Issue #185) so only
     * known, typed fields are persisted on a chat message. Resolved answers
     * keep just the fields the UI needs to render the result link — the raw
     * tool arguments (which may contain passwords or paths) are dropped once
     * the action has run.
     */
    private function normalizeConfirmation(array $raw): array {
        $name = is_string($raw['name'] ?? null) ? trim($raw['name']) : '';
        if ($name === '') {
            return ['resolved' => true];
        }
        $risk = (string)($raw['risk'] ?? 'mutating');
        $risk = in_array($risk, ['mutating', 'destructive'], true) ? $risk : 'mutating';
        $confirmation = [
            'name' => $name,
            'risk' => $risk,
            'resolved' => !empty($raw['resolved']),
        ];
        // The idempotency token (Issue #185) survives resolution so a second
        // confirmTool call for the same action can be rejected.
        $token = is_string($raw['token'] ?? null) ? trim($raw['token']) : '';
        if ($token !== '') {
            $confirmation['token'] = $token;
        }
        if (!empty($confirmation['resolved'])) {
            $url = (string)($raw['resultUrl'] ?? '');
            if ($url !== '') {
                $confirmation['resultUrl'] = $url;
            }
            return $confirmation;
        }
        $confirmation['arguments'] = is_array($raw['arguments'] ?? null) ? $raw['arguments'] : [];
        $missing = $raw['missing'] ?? [];
        $confirmation['missing'] = is_array($missing)
            ? array_values(array_map('strval', array_slice($missing, 0, 10)))
            : [];
        return $confirmation;
    }

    /**
     * Keep a bounded, redacted execution trace with the assistant message so
     * users can audit tool calls after a reload without persisting credentials
     * or unbounded connector responses.
     *
     * @return list<array<string,mixed>>
     */
    private function normalizeToolTrace(array $raw): array {
        $out = [];
        foreach (array_slice($raw, 0, 32) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = trim((string)($entry['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $state = (string)($entry['state'] ?? 'ok');
            if (!in_array($state, ['running', 'ok', 'bad'], true)) {
                $state = 'bad';
            }
            $item = ['name' => mb_substr($name, 0, 120), 'state' => $state];
            if (is_array($entry['arguments'] ?? null)) {
                $item['arguments'] = $this->clipTraceValue($entry['arguments']);
            }
            if (isset($entry['elapsed_ms']) && is_numeric($entry['elapsed_ms'])) {
                $item['elapsed_ms'] = max(0, min(180000, (int)$entry['elapsed_ms']));
            }
            if (array_key_exists('result', $entry)) {
                $item['result'] = $this->clipTraceValue($entry['result']);
            }
            $error = trim((string)($entry['error'] ?? ''));
            if ($error !== '') {
                $item['error'] = mb_substr($error, 0, 1000);
            }
            $url = trim((string)($entry['url'] ?? ''));
            if ($url !== '' && preg_match('#^https?://#i', $url)) {
                $item['url'] = mb_substr($url, 0, 2000);
            }
            $out[] = $item;
        }
        return $out;
    }

    private function clipTraceValue(mixed $value, int $depth = 0): mixed {
        if ($depth >= 3) {
            return '[…]';
        }
        if (is_array($value)) {
            $out = [];
            $count = 0;
            foreach ($value as $key => $child) {
                if ($count++ >= 24) {
                    break;
                }
                $keyString = (string)$key;
                if (preg_match('/(?:token|secret|password|api[_-]?key|authorization|cookie|stdin)/i', $keyString)) {
                    $out[$keyString] = '[redacted]';
                    continue;
                }
                $out[$keyString] = $this->clipTraceValue($child, $depth + 1);
            }
            return $out;
        }
        if (is_string($value)) {
            return mb_substr($value, 0, 4000);
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        return '[unavailable]';
    }

    /**
     * Idempotency guard for tool confirmations (Issue #185): claim a pending
     * confirmation token before executing its action so a second approve (e.g.
     * after a reload) cannot run a mutating tool twice.
     *
     * @return string 'ok' when claimed, 'already' when the token is claimed or
     *                resolved, 'none' when no pending confirmation carries it
     */
    public function claimConfirmation(string $user, string $id, string $token): string {
        if ($token === '') {
            return 'none';
        }
        return $this->withUserLock($user, function () use ($user, $id, $token): string {
            $all = $this->read($user);
            $changed = false;
            $status = 'none';
            foreach ($all as &$chat) {
                if (($chat['id'] ?? '') !== $id) {
                    continue;
                }
                for ($i = count($chat['messages']) - 1; $i >= 0; $i--) {
                    $conf = $chat['messages'][$i]['confirmation'] ?? null;
                    if (!is_array($conf) || ($conf['token'] ?? '') !== $token) {
                        continue;
                    }
                    if (!empty($conf['resolved']) || !empty($conf['claim'])) {
                        $status = 'already';
                    } else {
                        $chat['messages'][$i]['confirmation']['claim'] = true;
                        $status = 'ok';
                        $changed = true;
                    }
                    break;
                }
                break;
            }
            unset($chat);
            if ($changed) {
                $this->write($user, $all);
            }
            return $status;
        });
    }
}
