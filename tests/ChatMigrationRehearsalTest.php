<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Db\EncryptedChatRepository;
use OCA\EvaAi\Dto\ChatTurnRequest;
use OCA\EvaAi\Service\ChatStorageMigration;
use OCA\EvaAi\Service\ChatStore;
use OCA\EvaAi\Service\ChatStoreBusyException;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Rehearsal coverage for the encrypted AppData -> SQL chat migration
 * (issue #982): concurrent writers during the copy, worker termination
 * mid-import, rollback to AppData and incompatible-state activation guards.
 *
 * Runs a REAL EncryptedChatRepository (encryption included) on top of
 * FakeSqlChatDatabase plus a real ChatStore on an in-memory AppData file, so
 * the migration state machine, source fingerprints and lock semantics are
 * exercised end to end without a database server.
 */
final class ChatMigrationRehearsalTest extends TestCase {
	private const USER = 'alice';
	private const NAMESPACE = null; // resolved lazily: substr(hash('sha256', self::USER), 0, 40)

	private FakeSqlChatDatabase $db;
	private EncryptedChatRepository $sql;
	private ICrypto $crypto;
	private IAppDataFactory $appDataFactory;
	private LoggerInterface $logger;
	private ILockingProvider $locks;
	private IUserManager $users;
	private string $seedJson = '[]';
	private ?string $written = null;

	protected function setUp(): void {
		parent::setUp();
		if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
			$this->markTestSkipped('Nextcloud OCP interfaces are not available');
		}
		$this->db = new FakeSqlChatDatabase(fn(string $class): object => $this->createMock($class));
		$this->crypto = $this->createMock(ICrypto::class);
		$this->crypto->method('encrypt')->willReturnCallback(static fn(string $value): string => base64_encode($value));
		$this->crypto->method('decrypt')->willReturnCallback(static fn(string $value): string => (string)base64_decode($value, true));
		$this->sql = new EncryptedChatRepository($this->db->connection(), $this->crypto);

		$namespace = substr(hash('sha256', self::USER), 0, 40);
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturnCallback(fn(): string => $this->written ?? $this->seedJson);
		$file->method('putContent')->willReturnCallback(function (string $content): void {
			$this->written = $content;
		});
		$backup = $this->createMock(ISimpleFile::class);
		$backup->method('getContent')->willReturn('');
		$newFile = $this->createMock(ISimpleFile::class);

		$userFolder = $this->createMock(ISimpleFolder::class);
		$userFolder->method('fileExists')->willReturnCallback(
			static fn(string $name): bool => in_array($name, ['chats.json', 'chats.json.backup'], true)
		);
		$userFolder->method('getFile')->willReturnCallback(
			static fn(string $name): ISimpleFile => $name === 'chats.json.backup' ? $backup : $file
		);
		$userFolder->method('newFile')->willReturn($newFile);
		$userFolder->method('getDirectoryListing')->willReturn([]);

		$chatsFolder = $this->createMock(ISimpleFolder::class);
		$chatsFolder->method('getFolder')->willReturn($userFolder);
		$chatsFolder->method('getDirectoryListing')->willReturn([]);
		$chatsFolder->method('newFolder')->willReturn($userFolder);

		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->with('chats')->willReturn($chatsFolder);
		$appData->method('newFolder')->willReturn($chatsFolder);

		$this->appDataFactory = $this->createMock(IAppDataFactory::class);
		$this->appDataFactory->method('get')->with('eva_ai')->willReturn($appData);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->locks = $this->createMock(ILockingProvider::class);
		$this->locks->method('acquireLock');
		$this->locks->method('releaseLock');
		$this->locks->method('isLocked')->willReturn(false);
		$this->users = $this->createMock(IUserManager::class);
		$this->users->method('userExists')->willReturn(true);
	}

	// ------------------------------------------------------------------
	// Harness helpers
	// ------------------------------------------------------------------

	private function store(?ILockingProvider $locks = null): ChatStore {
		return new ChatStore($this->appDataFactory, $this->logger, $locks ?? $this->locks, $this->crypto, $this->sql);
	}

	private function migration(ChatStore $source): ChatStorageMigration {
		return new ChatStorageMigration($source, $this->sql, $this->users);
	}

	private function seed(array $chats): void {
		$this->seedJson = (string)json_encode($chats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$this->written = null;
	}

	private function chat(string $id, array $texts, int $rev = 1): array {
		$messages = [];
		foreach ($texts as $i => $text) {
			$messages[] = ['role' => $i % 2 === 0 ? 'user' : 'assistant', 'text' => $text, 'createdAt' => 1000 + $i];
		}
		return ['id' => $id, 'title' => 'Chat ' . $id, 'created' => 1000, 'updated' => 2000, 'rev' => $rev, 'messages' => $messages];
	}

	private function seedMany(int $count): void {
		$chats = [];
		for ($i = 1; $i <= $count; $i++) {
			$chats[] = $this->chat(sprintf('c%02d', $i), ['question ' . $i, 'answer ' . $i]);
		}
		$this->seed($chats);
	}

	/** ChatStore variant that fires callbacks inside migration hooks. */
	private function hookedStore(?\Closure $onSecondSnapshot = null, ?\Closure $beforeSourceLock = null, ?ILockingProvider $locks = null): ChatStore {
		return new class($this->appDataFactory, $this->logger, $locks ?? $this->locks, $this->crypto, $this->sql, $onSecondSnapshot, $beforeSourceLock) extends ChatStore {
			private int $snapshotCalls = 0;

			public function __construct(
				IAppDataFactory $factory,
				LoggerInterface $logger,
				ILockingProvider $lockingProvider,
				ICrypto $crypto,
				EncryptedChatRepository $sql,
				private readonly ?\Closure $onSecondSnapshot,
				private ?\Closure $beforeSourceLock,
			) {
				parent::__construct($factory, $logger, $lockingProvider, $crypto, $sql);
			}

			public function migrationSnapshot(string $user): array {
				$this->snapshotCalls++;
				if ($this->snapshotCalls === 2 && $this->onSecondSnapshot !== null) {
					($this->onSecondSnapshot)();
				}
				return parent::migrationSnapshot($user);
			}

			public function withMigrationSourceLock(string $user, callable $operation): mixed {
				if ($this->beforeSourceLock !== null) {
					$hook = $this->beforeSourceLock;
					$this->beforeSourceLock = null;
					$hook();
				}
				return parent::withMigrationSourceLock($user, $operation);
			}
		};
	}

	private function storedAppData(): array {
		$raw = (string)$this->written;
		self::assertStringStartsWith("EVA-CHAT-1\n", $raw, 'AppData chats must stay encrypted at rest');
		$decoded = json_decode((string)$this->crypto->decrypt(substr($raw, strlen("EVA-CHAT-1\n"))), true);
		self::assertIsArray($decoded);
		return $decoded;
	}

	private function messageTexts(array $chat): array {
		return array_map(static fn(array $m): string => (string)($m['text'] ?? ''), $chat['messages'] ?? []);
	}

	// ------------------------------------------------------------------
	// (a) Concurrent writer during the import
	// ------------------------------------------------------------------

	public function testConcurrentAppendDuringCopyIsDetectedAndConvergesAfterRetry(): void {
		$this->seed([$this->chat('c1', ['one', 'two']), $this->chat('c2', ['three'])]);
		// A second request acknowledges a new message while the migration is
		// between its source snapshot and its verification snapshot.
		$interloper = $this->store();
		$source = $this->hookedStore(function () use ($interloper): void {
			$interloper->append(self::USER, 'c1', 'user', 'concurrent-ack');
		});

		$result = $this->migration($source)->migrate(self::USER);

		// The fingerprint changed mid-copy: the run must NOT report complete.
		self::assertSame('source-changed-retry', $result['status']);
		$state = $this->sql->migrationState(self::USER);
		self::assertSame('failed', $state['state']);
		self::assertSame('source_changed', $state['error_code']);
		// AppData stays authoritative: the acknowledged message is preserved.
		$stored = $this->storedAppData();
		$c1 = $stored[array_search('c1', array_column($stored, 'id'), true)];
		self::assertContains('concurrent-ack', $this->messageTexts($c1));

		// Rerun imports the new snapshot; the message appears exactly once.
		$retry = $this->migration($this->store())->migrate(self::USER);
		self::assertSame('complete', $retry['status']);
		$sqlChat = $this->sql->chat(self::USER, 'c1');
		self::assertNotNull($sqlChat);
		$texts = $this->messageTexts($sqlChat);
		self::assertSame(1, count(array_keys($texts, 'concurrent-ack', true)), 'Acknowledged message must not be duplicated');
		self::assertSame(['one', 'two', 'concurrent-ack'], $texts);
	}

	public function testAppendWhileImportIsPausedKeepsAppDataAuthoritativeAndRerunConverges(): void {
		$this->seedMany(6);
		$first = $this->migration($this->store())->migrate(self::USER, 1);
		self::assertSame('in-progress', $first['status']);
		self::assertSame(5, $this->sql->chatCount(self::USER));

		// A writer appends to an already-copied chat while SQL reads are still
		// disabled: AppData is authoritative and the SQL mirror follows.
		$this->store()->append(self::USER, 'c01', 'user', 'late-ack');

		$second = $this->migration($this->store())->migrate(self::USER, 10);
		self::assertSame('complete', $second['status']);
		$sqlChat = $this->sql->chat(self::USER, 'c01');
		self::assertNotNull($sqlChat);
		$texts = $this->messageTexts($sqlChat);
		self::assertSame(1, count(array_keys($texts, 'late-ack', true)));
		self::assertSame(['question 1', 'answer 1', 'late-ack'], $texts);
		self::assertSame(6, $this->sql->chatCount(self::USER));
	}

	// ------------------------------------------------------------------
	// (b) Worker termination mid-import
	// ------------------------------------------------------------------

	public function testInterruptedImportResumesFromCheckpointWithoutLossOrDuplicates(): void {
		$this->seedMany(12);
		$first = $this->migration($this->store())->migrate(self::USER, 1);
		self::assertSame('in-progress', $first['status']);
		$state = $this->sql->migrationState(self::USER);
		self::assertSame('running', $state['state']);
		self::assertSame('c05', $state['cursor']);
		self::assertSame(5, $this->sql->chatCount(self::USER));

		// Simulated worker kill: a brand-new migration instance resumes from
		// the persisted checkpoint instead of restarting or skipping rows.
		$second = $this->migration($this->store())->migrate(self::USER, 10);
		self::assertSame('complete', $second['status']);
		self::assertSame(12, $second['chats']);
		self::assertSame(12, $this->sql->chatCount(self::USER));
		// Exactly one copy of every message row: no duplicates after resume.
		self::assertCount(24, $this->db->rows('eva_ai_chat_messages'));
		foreach (range(1, 12) as $i) {
			$id = sprintf('c%02d', $i);
			$chat = $this->sql->chat(self::USER, $id);
			self::assertNotNull($chat, $id);
			self::assertSame(['question ' . $i, 'answer ' . $i], $this->messageTexts($chat), $id);
		}
		self::assertSame('complete', $this->sql->migrationState(self::USER)['state']);
	}

	// ------------------------------------------------------------------
	// (c) Rollback: SQL -> AppData restore, then re-enable
	// ------------------------------------------------------------------

	public function testRollbackToAppDataPreservesMessagesAndStaysReadableAfterReenable(): void {
		$this->seed([$this->chat('c1', ['seed question', 'seed answer']), $this->chat('c2', ['other'])]);
		self::assertSame('complete', $this->migration($this->store())->migrate(self::USER)['status']);
		$this->migration($this->store())->enableSqlReads(self::USER);
		self::assertTrue($this->sql->sqlReadsEnabled(self::USER));

		// Writes now go to SQL only; AppData is intentionally stale.
		$this->store()->append(self::USER, 'c1', 'user', 'post-sql question');
		$this->store()->append(self::USER, 'c1', 'assistant', 'post-sql answer');
		$before = $this->store()->get(self::USER, 'c1');
		self::assertCount(4, $before['messages']);

		$restored = $this->migration($this->store())->disableSqlReads(self::USER);
		self::assertSame(2, $restored);
		self::assertFalse($this->sql->sqlReadsEnabled(self::USER));

		// AppData now holds the full current history, still encrypted.
		$stored = $this->storedAppData();
		$c1 = $stored[array_search('c1', array_column($stored, 'id'), true)];
		self::assertSame(['seed question', 'seed answer', 'post-sql question', 'post-sql answer'], $this->messageTexts($c1));
		// SQL rows remain encrypted at rest: no plaintext message text stored.
		foreach ($this->db->rows('eva_ai_chat_messages') as $row) {
			self::assertStringStartsWith("EVA-CHAT-1\n", (string)$row['encrypted_message']);
			self::assertStringNotContainsString('post-sql answer', (string)$row['encrypted_message']);
		}

		// Reads fall back to AppData and still see every message.
		$appDataChat = $this->store()->get(self::USER, 'c1');
		self::assertSame(['seed question', 'seed answer', 'post-sql question', 'post-sql answer'], $this->messageTexts($appDataChat));

		// Re-running the migration sees the restored snapshot as current and
		// re-activation verifies digests before flipping the flag back on.
		self::assertSame('already-current', $this->migration($this->store())->migrate(self::USER)['status']);
		$this->migration($this->store())->enableSqlReads(self::USER);
		$sqlChat = $this->store()->get(self::USER, 'c1');
		self::assertSame(['seed question', 'seed answer', 'post-sql question', 'post-sql answer'], $this->messageTexts($sqlChat));
	}

	// ------------------------------------------------------------------
	// (d) Incompatible / unsafe states fail closed
	// ------------------------------------------------------------------

	public function testSqlActivationRequiresACompletedImport(): void {
		$this->seedMany(6);
		self::assertSame('in-progress', $this->migration($this->store())->migrate(self::USER, 1)['status']);

		try {
			$this->migration($this->store())->enableSqlReads(self::USER);
			self::fail('Activation on a partial import must fail');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('stale or incomplete', $e->getMessage());
		}
		self::assertFalse($this->sql->sqlReadsEnabled(self::USER));
		self::assertSame('running', $this->sql->migrationState(self::USER)['state']);
	}

	public function testSqlActivationRejectsADivergedSqlCopy(): void {
		$this->seed([$this->chat('c1', ['one']), $this->chat('c2', ['two'])]);
		self::assertSame('complete', $this->migration($this->store())->migrate(self::USER)['status']);
		// Simulate a partially lost/rolled-back SQL copy: one chat row gone.
		$this->sql->deleteChat(self::USER, 'c2');

		try {
			$this->migration($this->store())->enableSqlReads(self::USER);
			self::fail('Activation with a diverged SQL copy must fail');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('expected chat count', $e->getMessage());
		}
		self::assertFalse($this->sql->sqlReadsEnabled(self::USER));
		// AppData remains fully readable and untouched.
		self::assertNotNull($this->store()->get(self::USER, 'c2'));
	}

	public function testSqlActivationRejectsAppDataChangedDuringActivation(): void {
		$this->seed([$this->chat('c1', ['one'])]);
		self::assertSame('complete', $this->migration($this->store())->migrate(self::USER)['status']);

		// The source file changes between the fingerprint snapshot and the
		// locked re-check inside enableSqlReads().
		$source = $this->hookedStore(null, function (): void {
			$this->written .= 'x';
		});
		try {
			$this->migration($source)->enableSqlReads(self::USER);
			self::fail('Activation across a mid-flight source change must fail');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('AppData changed during SQL read activation', $e->getMessage());
		}
		self::assertFalse($this->sql->sqlReadsEnabled(self::USER));
	}

	public function testSqlReadFlagCannotBeEnabledWithoutACompleteCheckpoint(): void {
		$this->sql->saveMigrationState(self::USER, 'running', null, 'deadbeef');
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('must be complete');
		$this->sql->setSqlReadsEnabled(self::USER, true);
	}

	// ------------------------------------------------------------------
	// Lock contention and turn-receipt idempotency
	// ------------------------------------------------------------------

	public function testLockContentionSurfacesBusyWithoutPartialWrites(): void {
		$this->seed([$this->chat('c1', ['one'])]);
		$busyLocks = $this->createMock(ILockingProvider::class);
		$busyLocks->method('acquireLock')->willThrowException(new \RuntimeException('lock backend unavailable'));
		$busyLocks->method('releaseLock');
		$busyStore = $this->store($busyLocks);

		try {
			$this->migration($busyStore)->migrate(self::USER);
			self::fail('Migration under a dead lock backend must report busy');
		} catch (ChatStoreBusyException) {
		}
		// No checkpoint and no imported rows may be left behind.
		self::assertNull($this->sql->migrationState(self::USER));
		self::assertSame([], $this->db->rows('eva_ai_chats'));

		try {
			$busyStore->append(self::USER, 'c1', 'user', 'must-not-land');
			self::fail('Appends under a dead lock backend must report busy');
		} catch (ChatStoreBusyException) {
		}
		self::assertNull($this->written, 'A busy append must never touch the stored file');
	}

	public function testRetriedTurnReceiptPreventsDuplicatesOnBothBackends(): void {
		$this->seed([['id' => 'c1', 'title' => '', 'created' => 1000, 'updated' => 1000, 'rev' => 1, 'messages' => []]]);
		$turn = ChatTurnRequest::fromArray([
			'requestId' => 'turn_1234567890123456',
			'expectedRev' => 1,
			'question' => 'Question',
			'answer' => ['text' => 'Answer'],
		]);

		// AppData path: a retried delivery is acknowledged once, never twice.
		$store = $this->store();
		self::assertSame(['ok' => true, 'rev' => 3], $store->appendTurn(self::USER, 'c1', $turn));
		self::assertSame(['ok' => true, 'rev' => 3], $store->appendTurn(self::USER, 'c1', $turn));
		self::assertCount(2, $store->get(self::USER, 'c1')['messages']);

		// SQL path: same idempotency guarantee after cutover.
		self::assertSame('complete', $this->migration($this->store())->migrate(self::USER)['status']);
		$this->migration($this->store())->enableSqlReads(self::USER);
		$rev = (int)$this->store()->get(self::USER, 'c1')['rev'];
		$sqlTurn = ChatTurnRequest::fromArray([
			'requestId' => 'turn_abcdefghijklmnop',
			'expectedRev' => $rev,
			'question' => 'Second question',
			'answer' => ['text' => 'Second answer'],
		]);
		$sqlStore = $this->store();
		self::assertSame(['ok' => true, 'rev' => $rev + 2], $sqlStore->appendTurn(self::USER, 'c1', $sqlTurn));
		self::assertSame(['ok' => true, 'rev' => $rev + 2], $sqlStore->appendTurn(self::USER, 'c1', $sqlTurn));
		self::assertCount(4, $sqlStore->get(self::USER, 'c1')['messages']);
		self::assertSame(4, count($this->sql->chat(self::USER, 'c1')['messages']));
	}
}
