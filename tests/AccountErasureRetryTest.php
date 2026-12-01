<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Db\{AccountCleanupRepository, ChunkMapper, DocumentMapper, VectorGenerationRepository, VectorOutboxRepository, VectorOwnerFenceRepository};
use OCA\EvaAi\Service\{AgentStore, AppConfig, BackgroundChatQueue, ChatStore, DirtyIndexStore, EmbeddingCache, UserDataService};
use OCA\EvaAi\Vector\{VectorGeneration, VectorStoreException};
use OCP\DB\IResult;
use OCP\IDBConnection;
use OCP\DB\QueryBuilder\{ICompositeExpression, IExpressionBuilder, IFunctionBuilder, IParameter, IQueryBuilder, IQueryFunction};
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\{IAppData, IRootFolder, NotFoundException};
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\{LoggerInterface, NullLogger};

/**
 * Durable account-erasure retry, backoff and stale-worker fencing
 * (issue #981, docs/ACCOUNT-ERASURE.md).
 *
 * The SQL repositories are exercised against scripted query builders: each
 * repository call consumes a fixed, ordered set of statements, so a queue of
 * fake builders reproduces the exact claim/renew/retry/complete sequence the
 * cron worker performs. Cross-database execution remains covered by
 * tests/runtime/account-erasure.php.
 */
final class AccountErasureRetryTest extends TestCase {
	private const USER = 'alice';

	protected function setUp(): void {
		parent::setUp();
		if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
			$this->markTestSkipped('Nextcloud OCP interfaces are not available');
		}
	}

	// ------------------------------------------------------------------
	// Fake query-builder plumbing
	// ------------------------------------------------------------------

	private function expressionBuilder(): IExpressionBuilder {
		$expr = $this->createMock(IExpressionBuilder::class);
		foreach (['andX', 'orX'] as $method) {
			$expr->method($method)->willReturn($this->createMock(ICompositeExpression::class));
		}
		foreach (['comparison', 'eq', 'neq', 'lt', 'lte', 'gt', 'gte', 'isNull', 'isNotNull',
			'like', 'notLike', 'iLike', 'notILike', 'in', 'notIn', 'emptyString', 'nonEmptyString'] as $method) {
			$expr->method($method)->willReturn('1=1');
		}
		return $expr;
	}

	private function functionBuilder(): IFunctionBuilder {
		$func = $this->createMock(IFunctionBuilder::class);
		$queryFunction = $this->createMock(IQueryFunction::class);
		foreach (['md5', 'concat', 'groupConcat', 'substring', 'sum', 'lower',
			'add', 'subtract', 'count', 'octetLength', 'charLength', 'max', 'min', 'greatest',
			'least', 'now'] as $method) {
			$func->method($method)->willReturn($queryFunction);
		}
		return $func;
	}

	/**
	 * A fluent query-builder mock that records bound values.
	 *
	 * @return array{0:IQueryBuilder,1:\stdClass} the builder and a holder with
	 *         ->named (list of IParameter), ->sets/->values (column => IParameter)
	 *         and ->ops (update|delete|insert|values actually invoked)
	 */
	private function makeQb(int $affected = 1, array|false $fetch = false, array $fetchAll = []): array {
		$h = new \stdClass();
		$h->named = [];
		$h->sets = [];
		$h->values = [];
		$h->ops = [];
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'selectAlias', 'selectDistinct', 'addSelect', 'from', 'join', 'innerJoin',
			'leftJoin', 'rightJoin', 'where', 'andWhere', 'orWhere', 'groupBy', 'addGroupBy',
			'having', 'andHaving', 'orHaving', 'orderBy', 'addOrderBy', 'setMaxResults',
			'setFirstResult', 'forUpdate', 'hintShardKey', 'runAcrossAllShards', 'resetQueryParts',
			'resetQueryPart', 'automaticTablePrefix'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		foreach (['update', 'delete', 'insert'] as $method) {
			$qb->method($method)->willReturnCallback(static function () use ($qb, $h, $method): IQueryBuilder {
				$h->ops[] = $method;
				return $qb;
			});
		}
		$qb->method('set')->willReturnCallback(static function (string $key, $value) use ($qb, $h): IQueryBuilder {
			$h->sets[$key] = $value;
			return $qb;
		});
		$qb->method('setValue')->willReturnCallback(static function (string $column, $value) use ($qb, $h): IQueryBuilder {
			$h->values[$column] = $value;
			return $qb;
		});
		$qb->method('values')->willReturnCallback(static function (array $values) use ($qb, $h): IQueryBuilder {
			$h->ops[] = 'values';
			$h->values[] = $values;
			return $qb;
		});
		$qb->method('expr')->willReturn($this->expressionBuilder());
		$qb->method('func')->willReturn($this->functionBuilder());
		$qb->method('createFunction')->willReturn($this->createMock(IQueryFunction::class));
		foreach (['createNamedParameter', 'createPositionalParameter'] as $method) {
			$qb->method($method)->willReturnCallback(static function ($value) use ($h): IParameter {
				$parameter = new class($value) implements IParameter {
					public function __construct(public mixed $value) {}
					public function __toString(): string { return '?'; }
				};
				$h->named[] = $parameter;
				return $parameter;
			});
		}
		$qb->method('executeStatement')->willReturn($affected);
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn($fetch);
		$result->method('fetchAssociative')->willReturn($fetch);
		$result->method('fetchAll')->willReturn($fetchAll);
		$result->method('fetchAllAssociative')->willReturn($fetchAll);
		$result->method('fetchOne')->willReturn(null);
		$result->method('fetchColumn')->willReturn(null);
		$result->method('closeCursor')->willReturn(true);
		$qb->method('executeQuery')->willReturn($result);
		$qb->method('getLastInsertId')->willReturn(42);
		return [$qb, $h];
	}

	private function pushWrite(array &$queue, int $affected = 1): \stdClass {
		[$qb, $h] = $this->makeQb($affected);
		$queue[] = $qb;
		return $h;
	}

	private function pushSelect(array &$queue, array|false $fetch, array $fetchAll = []): void {
		[$qb] = $this->makeQb(1, $fetch, $fetchAll);
		$queue[] = $qb;
	}

	/** IDBConnection whose getQueryBuilder() drains $queue in order. */
	private function dbWithQueue(array &$queue): IDBConnection {
		$db = $this->createMock(IDBConnection::class);
		$db->method('insertIgnoreConflict')->willReturn(1);
		$db->method('getQueryBuilder')->willReturnCallback(static function () use (&$queue): IQueryBuilder {
			if ($queue === []) {
				throw new \RuntimeException('Unexpected extra query builder request.');
			}
			return array_shift($queue);
		});
		return $db;
	}

	private function base64Crypto(): ICrypto {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn(string $value): string => base64_encode($value));
		$crypto->method('decrypt')->willReturnCallback(static fn(string $value): string => (string)base64_decode($value, true));
		return $crypto;
	}

	private static function cleanupOwnerHash(string $userId): string {
		return hash('sha256', "eva_ai:account-cleanup:\0" . $userId);
	}

	private static function cleanupClaim(string $userId, int $attempts = 1): array {
		return [
			'owner_hash' => self::cleanupOwnerHash($userId),
			'encrypted_user' => "EVA-DELETE-1\n" . base64_encode($userId),
			'attempts' => $attempts,
			'lease_token' => str_repeat('a', 32),
			'lease_until' => time() + 900,
		];
	}

	/** Number of cleanup steps replayed per claim (see UserDataService::cleanupSteps). */
	private const CLEANUP_STEP_COUNT = 9;

	// ------------------------------------------------------------------
	// Retry record shape and bounded backoff
	// ------------------------------------------------------------------

	public function testEnqueueStoresOnlyPurposeSeparatedHashAndEncryptedOwner(): void {
		$captured = [];
		$db = $this->createMock(IDBConnection::class);
		$db->method('insertIgnoreConflict')->willReturnCallback(
			static function (string $table, array $values) use (&$captured): int {
				$captured = ['table' => $table, 'values' => $values];
				return 1;
			}
		);
		$repo = new AccountCleanupRepository($db, $this->base64Crypto());
		$now = 1_700_000_000;

		$owner = $repo->enqueue(self::USER, $now);

		self::assertSame('eva_ai_account_cleanup', $captured['table']);
		$values = $captured['values'];
		self::assertSame(
			['owner_hash', 'encrypted_user', 'attempts', 'created_at', 'available_at',
				'lease_token', 'lease_until', 'last_error', 'updated_at'],
			array_keys($values),
		);
		self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $values['owner_hash']);
		self::assertSame($owner, $values['owner_hash']);
		// Erasure queue identifiers must stay unlinkable from vector-owner fence hashes.
		self::assertNotSame(VectorOwnerFenceRepository::ownerHash(self::USER), $values['owner_hash']);
		self::assertStringStartsWith("EVA-DELETE-1\n", $values['encrypted_user']);
		self::assertLessThanOrEqual(8192, strlen($values['encrypted_user']));
		self::assertStringNotContainsString(self::USER, $values['encrypted_user']);
		self::assertSame(self::USER, base64_decode(substr($values['encrypted_user'], strlen("EVA-DELETE-1\n")), true));
		self::assertSame(0, $values['attempts']);
		self::assertNull($values['lease_token']);
		self::assertNull($values['lease_until']);
		self::assertNull($values['last_error']);
		self::assertSame($now, $values['created_at']);
		self::assertSame($now, $values['available_at']);
		self::assertSame($now, $values['updated_at']);
	}

	public function testRetryBackoffIsBoundedExponentialAndReasonIsSanitized(): void {
		$now = 1_700_000_000;
		foreach ([1, 2, 3, 10, 11, 12, 13, 40] as $attempts) {
			$queue = [];
			$holder = $this->pushWrite($queue);
			$repo = new AccountCleanupRepository($this->dbWithQueue($queue), $this->base64Crypto());
			$claim = self::cleanupClaim(self::USER, $attempts);
			$claim['owner_hash'] = str_repeat('b', 64);
			$claim['lease_token'] = 'worker-token';

			self::assertTrue($repo->retry($claim, 'step_index', $now), "attempts={$attempts}");

			$base = 30 * (2 ** min(11, $attempts - 1));
			$availableAt = $holder->sets['available_at']->value;
			self::assertIsInt($availableAt);
			self::assertGreaterThanOrEqual($now + $base, $availableAt, "attempts={$attempts}");
			self::assertLessThanOrEqual($now + $base + 15, $availableAt, "attempts={$attempts}");
			// The documented bound: the exponent is capped, so delay never exceeds ~17h.
			self::assertLessThanOrEqual($now + 61455, $availableAt, "attempts={$attempts}");
			// retry() releases the lease (lease_token/lease_until -> NULL) and
			// records the sanitized reason; the worker token only appears in WHERE.
			self::assertSame('step_index', $holder->sets['last_error']->value);
			self::assertNull($holder->sets['lease_token']->value);
			self::assertNull($holder->sets['lease_until']->value);
			self::assertContains('worker-token', array_map(static fn(IParameter $p): mixed => $p->value, $holder->named));
			self::assertSame(['update'], $holder->ops);
			self::assertSame([], $queue);
		}
	}

	public function testRetrySanitizesInvalidReasonCode(): void {
		$queue = [];
		$holder = $this->pushWrite($queue);
		$repo = new AccountCleanupRepository($this->dbWithQueue($queue), $this->base64Crypto());
		$claim = self::cleanupClaim(self::USER, 2);
		$claim['owner_hash'] = str_repeat('c', 64);
		$claim['lease_token'] = 'worker-token';

		self::assertTrue($repo->retry($claim, 'DROP TABLE users; --', 1_700_000_000));

		self::assertSame('cleanup_failed', $holder->sets['last_error']->value);
	}

	public function testDecryptOwnerRejectsTamperedOrMalformedRecords(): void {
		$repo = new AccountCleanupRepository($this->createMock(IDBConnection::class), $this->base64Crypto());
		$valid = self::cleanupClaim(self::USER);

		// Round-trip works for an authentic record.
		self::assertSame(self::USER, $repo->decryptOwner($valid));

		$tampered = $valid;
		$tampered['owner_hash'] = self::cleanupOwnerHash('mallory');
		try {
			$repo->decryptOwner($tampered);
			self::fail('Expected tampered owner hash to be rejected.');
		} catch (\UnexpectedValueException) {
		}

		$badPrefix = $valid;
		$badPrefix['encrypted_user'] = 'plaintext:' . base64_encode(self::USER);
		try {
			$repo->decryptOwner($badPrefix);
			self::fail('Expected missing encryption prefix to be rejected.');
		} catch (\UnexpectedValueException) {
		}

		$badHash = $valid;
		$badHash['owner_hash'] = 'not-a-hash';
		try {
			$repo->decryptOwner($badHash);
			self::fail('Expected malformed owner hash to be rejected.');
		} catch (\UnexpectedValueException) {
		}
	}

	// ------------------------------------------------------------------
	// End-to-end claim processing through UserDataService
	// ------------------------------------------------------------------

	/**
	 * @return array{0:UserDataService,1:AppConfig&\PHPUnit\Framework\MockObject\MockObject,2:ChatStore&\PHPUnit\Framework\MockObject\MockObject,3:DirtyIndexStore&\PHPUnit\Framework\MockObject\MockObject,4:AgentStore&\PHPUnit\Framework\MockObject\MockObject,5:DocumentMapper&\PHPUnit\Framework\MockObject\MockObject,6:ChunkMapper&\PHPUnit\Framework\MockObject\MockObject,7:EmbeddingCache&\PHPUnit\Framework\MockObject\MockObject}
	 */
	private function erasureService(array &$queue, ?VectorGenerationRepository $vectorGenerations = null): array {
		$config = $this->createMock(AppConfig::class);
		$chats = $this->createMock(ChatStore::class);
		$dirty = $this->createMock(DirtyIndexStore::class);
		$agent = $this->createMock(AgentStore::class);
		$iConfig = $this->createMock(IConfig::class);
		$iConfig->method('getAppValue')->willReturn('["' . self::USER . '","bob"]');
		$iConfig->method('setAppValue');
		$iConfig->method('getUserValue')->willReturn('');
		$iConfig->method('deleteUserValue');
		$locks = $this->createMock(ILockingProvider::class);
		$locks->method('acquireLock');
		$locks->method('releaseLock');
		$queueStore = new BackgroundChatQueue($iConfig, $locks, new NullLogger());
		$documents = $this->createMock(DocumentMapper::class);
		$chunks = $this->createMock(ChunkMapper::class);
		$embeddings = $this->createMock(EmbeddingCache::class);
		$root = $this->createMock(IRootFolder::class);
		$factory = $this->createMock(IAppDataFactory::class);
		$appData = $this->createMock(IAppData::class);
		$factory->method('get')->with('eva_ai')->willReturn($appData);
		$appData->method('getFolder')->willThrowException(new NotFoundException('missing'));
		$logger = $this->createMock(LoggerInterface::class);

		$service = new UserDataService(
			$config,
			$chats,
			$dirty,
			$agent,
			$queueStore,
			$documents,
			$chunks,
			$embeddings,
			$root,
			$factory,
			$logger,
			vectorGenerations: $vectorGenerations,
			generationBuilds: null,
			generationVerifications: null,
			accountCleanup: new AccountCleanupRepository($this->dbWithQueue($queue), $this->base64Crypto()),
		);

		return [$service, $config, $chats, $dirty, $agent, $documents, $chunks, $embeddings];
	}

	public function testFailedStepIsRetriedAndFullSequenceConverges(): void {
		$queue = [];
		[$service, $config, $chats, $dirty, $agent, $documents, $chunks, $embeddings] = $this->erasureService($queue);

		// Every cleanup step must run once per attempt so a transient failure
		// cannot leave a partially erased account behind.
		$documents->expects(self::exactly(2))->method('deleteByUser')->with(self::USER);
		$chunks->expects(self::exactly(2))->method('deleteForUser')->with(self::USER);
		$embeddings->expects(self::exactly(2))->method('clearUserForErasure')->with(self::USER);
		$dirty->expects(self::exactly(2))->method('deleteUserData')->with(self::USER);
		$agent->expects(self::exactly(2))->method('deleteUserData')->with(self::USER);
		$config->expects(self::exactly(2))->method('deleteUserValues')->with(self::USER);

		$chatCalls = 0;
		$chats->expects(self::exactly(2))->method('deleteUserData')->with(self::USER)
			->willReturnCallback(static function () use (&$chatCalls): void {
				$chatCalls++;
				if ($chatCalls === 1) {
					throw new \RuntimeException('transient chat store failure');
				}
			});

		$claim = self::cleanupClaim(self::USER);
		$before = time();

		// Tick 1 (account-deletion listener path): enqueue + claim + process.
		// Statement order: claim UPDATE, claim SELECT, renew x9, retry UPDATE.
		$this->pushWrite($queue);
		$this->pushSelect($queue, $claim);
		for ($i = 0; $i < self::CLEANUP_STEP_COUNT; $i++) {
			$this->pushWrite($queue);
		}
		$retryHolder = $this->pushWrite($queue);

		// Tick 2 (cron path): claimNext SELECT, claim UPDATE, claim SELECT,
		// renew x9, complete DELETE.
		$this->pushSelect($queue, ['owner_hash' => $claim['owner_hash']]);
		$this->pushWrite($queue);
		$this->pushSelect($queue, $claim);
		for ($i = 0; $i < self::CLEANUP_STEP_COUNT; $i++) {
			$this->pushWrite($queue);
		}
		$completeHolder = $this->pushWrite($queue);

		$service->cleanupDeletedAccount(self::USER);
		self::assertTrue($service->retryPendingAccountCleanup());

		// The failed step deferred the record instead of completing it.
		self::assertSame('step_chats', $retryHolder->sets['last_error']->value);
		$availableAt = $retryHolder->sets['available_at']->value;
		self::assertIsInt($availableAt);
		self::assertGreaterThan($before, $availableAt, 'Failed cleanup must be rescheduled, not retried inline.');
		self::assertLessThanOrEqual($before + 61500, $availableAt);

		// The replayed claim finished and deleted the durable record.
		self::assertSame(['delete'], $completeHolder->ops);
		self::assertSame([], $queue, 'Every scripted statement must be consumed exactly once.');
	}

	public function testErasureDelegatesIndexRemovalThroughVectorGenerationRepository(): void {
		$queue = [];
		$vectorGenerations = $this->createMock(VectorGenerationRepository::class);
		[$service, , , , , $documents, $chunks] = $this->erasureService($queue, $vectorGenerations);

		// The SQL index delete must run inside deleteUser() so remote vector
		// erasure intent is enqueued in the same fenced transaction.
		$documents->expects(self::once())->method('deleteByUser')->with(self::USER);
		$chunks->expects(self::once())->method('deleteForUser')->with(self::USER);
		$vectorGenerations->expects(self::once())->method('deleteUser')
			->with(self::USER, self::isType('callable'))
			->willReturnCallback(static function (string $userId, callable $deleteIndex): void {
				self::assertSame(self::USER, $userId);
				$deleteIndex();
			});

		// Single successful tick: claim UPDATE, claim SELECT, renew x9, complete DELETE.
		$this->pushWrite($queue);
		$this->pushSelect($queue, self::cleanupClaim(self::USER));
		for ($i = 0; $i < self::CLEANUP_STEP_COUNT; $i++) {
			$this->pushWrite($queue);
		}
		$completeHolder = $this->pushWrite($queue);

		$service->cleanupDeletedAccount(self::USER);

		self::assertSame(['delete'], $completeHolder->ops);
		self::assertSame([], $queue);
	}

	// ------------------------------------------------------------------
	// Stale-worker fencing (VectorOwnerFenceRepository)
	// ------------------------------------------------------------------

	/** IDBConnection mock whose transaction flag lives on $tx->on. */
	private function fencedDb(array &$queue, \stdClass $tx): IDBConnection {
		$db = $this->createMock(IDBConnection::class);
		$db->method('insertIgnoreConflict')->willReturn(1);
		$db->method('inTransaction')->willReturnCallback(static fn(): bool => $tx->on);
		$db->method('getQueryBuilder')->willReturnCallback(static function () use (&$queue): IQueryBuilder {
			if ($queue === []) {
				throw new \RuntimeException('Unexpected extra query builder request.');
			}
			return array_shift($queue);
		});
		return $db;
	}

	private function outboxRunningInTransaction(\stdClass $tx): VectorOutboxRepository {
		$outbox = $this->createMock(VectorOutboxRepository::class);
		$outbox->method('transaction')->willReturnCallback(
			static function (callable $mutation) use ($tx): mixed {
				$tx->on = true;
				try {
					return $mutation();
				} finally {
					$tx->on = false;
				}
			}
		);
		return $outbox;
	}

	public function testBeginErasureBlocksOwnerAndStaleWorkerWriteIsRejected(): void {
		$tx = new \stdClass();
		$tx->on = false;
		$queue = [];
		$beginHolder = $this->pushWrite($queue, 1);   // beginErasure UPDATE -> blocked
		$lockHolder = $this->pushWrite($queue, 0);   // lockOpen UPDATE -> 0 rows (state=blocked)
		$db = $this->fencedDb($queue, $tx);
		$owners = new VectorOwnerFenceRepository($db, $this->outboxRunningInTransaction($tx));

		$owners->beginErasure(self::USER);

		// The fence commits 'blocked' for this owner's hash before cleanup runs.
		// (sets['revision'] holds an IQueryFunction, not a bound parameter.)
		self::assertContains('blocked', array_map(static fn($p): mixed => $p instanceof IParameter ? $p->value : null, $beginHolder->sets));
		self::assertContains(
			VectorOwnerFenceRepository::ownerHash(self::USER),
			array_map(static fn(IParameter $p): mixed => $p->value, $beginHolder->named),
		);
		self::assertSame(['update'], $beginHolder->ops);

		// A stale indexing/generation worker holding a mutation transaction is
		// fenced out: the guarded UPDATE matches no 'open' row.
		$tx->on = true;
		try {
			$owners->lockOpen(self::USER);
			self::fail('Expected stale worker write to be rejected after erasure.');
		} catch (VectorStoreException $e) {
			self::assertSame('owner_erased', $e->reason);
		}
		self::assertSame(['update'], $lockHolder->ops);
		self::assertSame([], $queue);
	}

	public function testOpenOwnerAllowsGuardedWritesAndMutations(): void {
		$tx = new \stdClass();
		$tx->on = true;
		$queue = [];
		$lockHolder = $this->pushWrite($queue, 1);
		$db = $this->fencedDb($queue, $tx);
		$owners = new VectorOwnerFenceRepository($db, $this->outboxRunningInTransaction($tx));

		$owners->lockOpen(self::USER);
		self::assertSame(['update'], $lockHolder->ops);
		self::assertSame([], $queue);

		// mutateOpen inside an existing transaction runs lockOpen then the write.
		$queue = [];
		$holders = [];
		$holders[] = $this->pushWrite($queue, 1);
		// fencedDb captured $queue by reference at construction; rebuild the db
		// against the fresh queue.
		$db = $this->fencedDb($queue, $tx);
		$owners = new VectorOwnerFenceRepository($db, $this->outboxRunningInTransaction($tx));
		$ran = false;
		$owners->mutateOpen(self::USER, static function () use (&$ran): void {
			$ran = true;
		});
		self::assertTrue($ran);
		self::assertSame([], $queue);
	}

	public function testMutateOpenRejectsUserConfigWriteAfterErasure(): void {
		$tx = new \stdClass();
		$tx->on = true;
		$queue = [];
		$this->pushWrite($queue, 0); // lockOpen inside mutateOpen matches no open row
		$db = $this->fencedDb($queue, $tx);
		$owners = new VectorOwnerFenceRepository($db, $this->outboxRunningInTransaction($tx));

		$ran = false;
		try {
			$owners->mutateOpen(self::USER, static function () use (&$ran): void {
				$ran = true;
			});
			self::fail('Expected fenced mutation to be rejected.');
		} catch (VectorStoreException $e) {
			self::assertSame('owner_erased', $e->reason);
		}
		self::assertFalse($ran, 'The fenced mutation must not run for an erased owner.');
	}

	// ------------------------------------------------------------------
	// Vector outbox: remote erasure stays queued until acknowledged
	// ------------------------------------------------------------------

	private function generation(): VectorGeneration {
		return new VectorGeneration(
			str_repeat('a', 32), self::USER, 'qdrant', 'openai_compatible', 'prof1',
			'embedding-model', str_repeat('b', 64), 3, 900, 120,
		);
	}

	public function testGenerationErasureIsEnqueuedAsPendingDurableIntent(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->method('inTransaction')->willReturn(true);
		$queue = [];
		[$qb, $insertHolder] = $this->makeQb(1);
		$queue[] = $qb;
		$db->method('getQueryBuilder')->willReturnCallback(static function () use (&$queue): IQueryBuilder {
			if ($queue === []) {
				throw new \RuntimeException('Unexpected extra query builder request.');
			}
			return array_shift($queue);
		});

		$outbox = new VectorOutboxRepository($db);
		$generation = $this->generation();
		$id = $outbox->enqueue($generation, str_repeat('c', 64), 'delete_generation');

		self::assertSame(42, $id);
		$values = array_map(static fn(IParameter $p): mixed => $p->value, $insertHolder->values);
		self::assertSame('pending', $values['state']);
		self::assertSame('delete_generation', $values['operation']);
		self::assertSame(self::USER, $values['user_id']);
		self::assertSame($generation->id, $values['generation_id']);
		self::assertSame(str_repeat('c', 64), $values['target_hash']);
		self::assertNull($values['document_id']);
		self::assertNull($values['chunk_id']);
		self::assertSame(0, $values['attempts']);
		self::assertContains('insert', $insertHolder->ops);
		self::assertSame([], $queue);
	}

	public function testErasureEventIsClaimedAndAcknowledgedOnlyViaLease(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->method('inTransaction')->willReturn(true);
		$queue = [];
		$db->method('getQueryBuilder')->willReturnCallback(static function () use (&$queue): IQueryBuilder {
			if ($queue === []) {
				throw new \RuntimeException('Unexpected extra query builder request.');
			}
			return array_shift($queue);
		});
		$outbox = new VectorOutboxRepository($db);
		$now = 1_700_000_000;

		// The pending erasure event is claimable by the guarded worker.
		$this->pushSelect($queue, [
			'id' => 7, 'state' => 'pending', 'attempts' => 0, 'lease_token' => null,
			'lease_until' => null, 'available_at' => $now,
		]);
		$claimHolder = $this->pushWrite($queue, 1);
		$claimed = $outbox->claim($now, 120, 'delete_generation');
		self::assertNotNull($claimed);
		self::assertSame(7, $claimed['id']);
		self::assertSame('processing', $claimed['state']);
		self::assertSame(1, $claimed['attempts']);
		self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $claimed['lease_token']);
		self::assertSame($now + 120, $claimed['lease_until']);
		self::assertSame(['update'], $claimHolder->ops);

		// A stale worker cannot acknowledge the event: complete() is a CAS on
		// id + lease_token + state=processing, so a mismatched token affects 0 rows.
		$staleHolder = $this->pushWrite($queue, 0);
		self::assertFalse($outbox->complete(7, str_repeat('f', 32), $now));
		self::assertSame(['update'], $staleHolder->ops);

		// The real lease holder marks it delivered.
		$this->pushWrite($queue, 1);
		self::assertTrue($outbox->complete(7, $claimed['lease_token'], $now));
		self::assertSame([], $queue);
	}
}
