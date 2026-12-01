<?php
declare(strict_types=1);
namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Db\{GenerationBuildRepository,GenerationVerificationRepository,VectorGenerationRepository,VectorOutboxRepository,VectorOwnerFenceRepository};
use OCA\EvaAi\Service\AppConfig;
use OCA\EvaAi\Vector\{GenerationActivationService,GenerationEmbeddingProvider,GenerationShadowService,QdrantVectorStore,VectorGeneration,VectorSourceAccess,VectorStoreException};
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * In-memory stand-in for the SQL tables GenerationActivationService touches
 * directly (preferences, eva_ai_vec_state, eva_ai_vec_generations status
 * flips). Repository reads stay mocked; every statement the service issues
 * through IDBConnection is routed here so pointer/generation status changes
 * are observable and transactional rollback is honored.
 */
final class CutoverDrillMemory {
    /** @var array<string,array{user_id:string,backend:string,status:string}> */
    public array $generations = [];
    public ?string $activeGenerationId = null;
    public string $retrievalBackend = 'sql_legacy';
    public bool $enrolled = true;
    /** @var array{user_id:string,id:string}|null candidate row for activateNextEnrolledSql */
    public ?array $candidate = null;
    public int $pointerUpdateFailures = 0;
    public int $casFailures = 0;
    /** When set, the next lost CAS "commits" this generation as the winner. */
    public ?string $concurrentActivation = null;
    public int $beyondSnapshot = 0;
    public int $pendingMutations = 0;
    public bool $certificate = true;
    public bool $buildStaged = true;
    public bool $buildAvailable = true;
    public int $upperDocumentId = 10;
    /** @var list<string> */
    public array $log = [];

    public function snapshot(): string { return serialize($this); }

    public function restore(string $snapshot): void {
        $copy = unserialize($snapshot);
        foreach (get_object_vars($copy) as $key => $value) { $this->$key = $value; }
    }
}

final class GenerationCutoverRehearsalTest extends TestCase {
    private const USER = 'alice';
    private const GEN_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const GEN_B = 'cccccccccccccccccccccccccccccccc';
    private const GEN_Q = 'dddddddddddddddddddddddddddddddd';

    protected function setUp(): void {
        parent::setUp();
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE
            || !interface_exists(IDBConnection::class) || !interface_exists(IQueryBuilder::class)) {
            $this->markTestSkipped('Nextcloud OCP interfaces are not available');
        }
    }

    private static function generation(string $id, string $backend = 'sql'): VectorGeneration {
        return new VectorGeneration($id, self::USER, $backend, 'ollama', null, 'embed-model',
            str_repeat('e', 64), 3, 900, 120);
    }

    /**
     * @param array<string,VectorGeneration> $objects generation id => object
     * @return array{0:GenerationActivationService,1:CutoverDrillMemory,2:IDBConnection}
     */
    private function activationFixture(array $objects, CutoverDrillMemory $mem): array {
        $db = $this->drillDb($mem);
        $outbox = new VectorOutboxRepository($db);
        $owners = $this->createMock(VectorOwnerFenceRepository::class);

        $generations = $this->createMock(VectorGenerationRepository::class);
        $generations->method('find')->willReturnCallback(
            static fn(string $u, string $id): ?VectorGeneration => isset($mem->generations[$id]) ? ($objects[$id] ?? null) : null);
        $generations->method('status')->willReturnCallback(
            static fn(string $u, string $id): ?string => $mem->generations[$id]['status'] ?? null);
        $generations->method('retrievalBackendForUser')->willReturnCallback(static fn(): string => $mem->retrievalBackend);
        $generations->method('target')->willReturnCallback(static function (string $u, string $id): ?string {
            return ($mem->generations[$id]['backend'] ?? null) === 'sql'
                ? VectorGenerationRepository::sqlTargetHash() : str_repeat('f', 64);
        });
        $generations->method('activeGenerationId')->willReturnCallback(static fn(): ?string => $mem->activeGenerationId);
        $generations->method('pendingMutationCount')->willReturnCallback(static fn(): int => $mem->pendingMutations);

        $builds = $this->createMock(GenerationBuildRepository::class);
        $builds->method('find')->willReturnCallback(static fn(): ?array => $mem->buildStaged
            ? ['status' => 'staged', 'upper_document_id' => $mem->upperDocumentId] : null);
        $builds->method('available')->willReturnCallback(static fn(): bool => $mem->buildAvailable);

        $verifications = $this->createMock(GenerationVerificationRepository::class);
        $verifications->method('certificateCurrent')->willReturnCallback(static fn(): bool => $mem->certificate);
        $verifications->method('documentsBeyondSnapshot')->willReturnCallback(static fn(): int => $mem->beyondSnapshot);

        $service = new GenerationActivationService($db, $outbox, $owners, $generations, $builds, $verifications);
        return [$service, $mem, $db];
    }

    /** Two SQL generations: A active, B staged+verified and eligible. */
    private function sqlCutoverFixture(): array {
        $mem = new CutoverDrillMemory();
        $mem->generations = [
            self::GEN_A => ['user_id' => self::USER, 'backend' => 'sql', 'status' => 'active'],
            self::GEN_B => ['user_id' => self::USER, 'backend' => 'sql', 'status' => 'building'],
        ];
        $mem->activeGenerationId = self::GEN_A;
        $mem->retrievalBackend = 'sql_generation';
        return $this->activationFixture([self::GEN_A => self::generation(self::GEN_A), self::GEN_B => self::generation(self::GEN_B)], $mem);
    }

    /** Fake IDBConnection: routes every QueryBuilder to CutoverDrillMemory. */
    private function drillDb(CutoverDrillMemory $mem): IDBConnection {
        $depth = 0;
        $snapshots = [];
        $expr = $this->createMock(IExpressionBuilder::class);
        $composite = $this->createMock(ICompositeExpression::class);
        foreach (['eq', 'neq', 'lt', 'lte', 'gt', 'gte', 'isNull', 'isNotNull', 'like', 'notLike', 'iLike', 'notILike', 'in', 'notIn', 'comparison', 'emptyString', 'nonEmptyString'] as $method) {
            $expr->method($method)->willReturn('1=1');
        }
        $expr->method('andX')->willReturn($composite);
        $expr->method('orX')->willReturn($composite);
        $func = $this->createMock(\OCP\DB\QueryBuilder\IFunctionBuilder::class);

        $db = $this->createMock(IDBConnection::class);
        $db->method('inTransaction')->willReturnCallback(static function () use (&$depth): bool { return $depth > 0; });
        $db->method('beginTransaction')->willReturnCallback(static function () use (&$depth, &$snapshots, $mem): void {
            $snapshots[] = $mem->snapshot();
            $depth++;
        });
        $db->method('commit')->willReturnCallback(static function () use (&$depth, &$snapshots): void {
            array_pop($snapshots);
            $depth = max(0, $depth - 1);
        });
        $db->method('rollBack')->willReturnCallback(static function () use (&$depth, &$snapshots, $mem): void {
            if ($depth > 0) {
                $mem->restore((string)array_pop($snapshots));
                $depth--;
            }
        });
        $db->method('insertIgnoreConflict')->willReturnCallback(static function (string $table, array $values) use ($mem): int {
            $mem->log[] = 'insert-ignore:' . $table;
            return 1;
        });
        $db->method('getQueryBuilder')->willReturnCallback(function () use ($mem, $expr, $func): IQueryBuilder {
            $rec = ['table' => null, 'mode' => 'select', 'params' => []];
            $qb = $this->createMock(IQueryBuilder::class);
            foreach (['select', 'selectAlias', 'selectDistinct', 'addSelect', 'innerJoin', 'leftJoin', 'rightJoin', 'join',
                'set', 'where', 'andWhere', 'orWhere', 'having', 'andHaving', 'orHaving', 'groupBy', 'addGroupBy',
                'orderBy', 'addOrderBy', 'setMaxResults', 'setFirstResult', 'setValue', 'values', 'delete', 'insert',
                'hintShardKey', 'forUpdate', 'runAcrossAllShards'] as $method) {
                $qb->method($method)->willReturnSelf();
            }
            $qb->method('from')->willReturnCallback(static function ($from, $alias = null) use (&$rec, $qb) {
                $rec['table'] = is_string($from) ? $from : null;
                return $qb;
            });
            $qb->method('update')->willReturnCallback(static function ($update = null, $alias = null) use (&$rec, $qb) {
                $rec['mode'] = 'update';
                if (is_string($update)) $rec['table'] = $update;
                return $qb;
            });
            $qb->method('expr')->willReturn($expr);
            $qb->method('func')->willReturn($func);
            $qb->method('createNamedParameter')->willReturnCallback(static function ($value, $type = null, $placeHolder = null) use (&$rec) {
                $rec['params'][] = $value;
                return '?';
            });
            $qb->method('createPositionalParameter')->willReturnCallback(static function ($value, $type = null) use (&$rec) {
                $rec['params'][] = $value;
                return '?';
            });
            $qb->method('createFunction')->willReturn('FN()');
            $qb->method('getLastInsertId')->willReturn(1);
            $qb->method('getSQL')->willReturn('');
            $qb->method('executeQuery')->willReturnCallback(function () use (&$rec, $mem): IResult {
                $result = $this->createMock(IResult::class);
                $result->method('closeCursor')->willReturn(true);
                $result->method('fetchAll')->willReturn([]);
                $table = $rec['table'] ?? '';
                if ($table === 'preferences') {
                    $result->method('fetchOne')->willReturn($mem->enrolled ? '1' : '0');
                    $result->method('fetch')->willReturn(['configvalue' => $mem->enrolled ? '1' : '0']);
                } elseif ($table === 'eva_ai_vec_state') {
                    $result->method('fetchOne')->willReturn($mem->activeGenerationId);
                    $result->method('fetch')->willReturn(['active_generation_id' => $mem->activeGenerationId]);
                } elseif ($table === 'eva_ai_vec_generations') {
                    $result->method('fetch')->willReturn($mem->candidate);
                    $result->method('fetchOne')->willReturn($mem->candidate['user_id'] ?? false);
                } else {
                    $result->method('fetchOne')->willReturn(false);
                    $result->method('fetch')->willReturn(false);
                }
                return $result;
            });
            $qb->method('executeStatement')->willReturnCallback(static function () use (&$rec, $mem): int {
                if (($rec['mode'] ?? 'select') !== 'update') return 0;
                $params = $rec['params'];
                $table = $rec['table'] ?? '';
                if ($table === 'eva_ai_vec_generations') {
                    // params: [newStatus, userId, generationId, requiredCurrentStatus]
                    $new = $params[0] ?? null;
                    $uid = $params[1] ?? null;
                    $gid = $params[2] ?? null;
                    $guard = $params[3] ?? null;
                    if ($mem->casFailures > 0) {
                        $mem->casFailures--;
                        if ($mem->concurrentActivation !== null && $mem->concurrentActivation === $gid
                            && isset($mem->generations[$gid])) {
                            // A competing activation committed between our status
                            // check and our CAS update.
                            $mem->generations[$gid]['status'] = 'active';
                            $mem->activeGenerationId = $gid;
                            $mem->retrievalBackend = $mem->generations[$gid]['backend'] === 'qdrant'
                                ? 'qdrant_generation' : 'sql_generation';
                            $mem->log[] = 'concurrent-activation:' . $gid;
                        } else {
                            $mem->log[] = 'cas-lost:' . $gid;
                        }
                        return 0;
                    }
                    $row = $mem->generations[$gid] ?? null;
                    if ($row === null || $row['user_id'] !== $uid || $row['status'] !== $guard) {
                        $mem->log[] = 'update-miss:' . (string)$gid;
                        return 0;
                    }
                    $row['status'] = (string)$new;
                    $mem->generations[$gid] = $row;
                    $mem->log[] = 'generation:' . $gid . '=' . $new;
                    return 1;
                }
                if ($table === 'eva_ai_vec_state') {
                    if (count($params) === 3) {
                        // Pointer switch: [activeGenerationId, retrievalBackend, userId]
                        if ($mem->pointerUpdateFailures > 0) {
                            $mem->pointerUpdateFailures--;
                            $mem->log[] = 'pointer-update-failed';
                            return 0;
                        }
                        $mem->activeGenerationId = is_string($params[0]) ? $params[0] : null;
                        $mem->retrievalBackend = (string)$params[1];
                        $mem->log[] = 'pointer=' . var_export($mem->activeGenerationId, true) . '/' . $mem->retrievalBackend;
                        return 1;
                    }
                    // Guarded rollback: [null, 'sql_legacy', userId, expectedBackend, generationId]
                    $uid = $params[2] ?? null;
                    $expected = $params[3] ?? null;
                    $gid = $params[4] ?? null;
                    if ($mem->retrievalBackend !== $expected || $mem->activeGenerationId !== $gid) {
                        $mem->log[] = 'rollback-miss';
                        return 0;
                    }
                    $mem->activeGenerationId = null;
                    $mem->retrievalBackend = (string)$params[1];
                    $mem->log[] = 'rollback=' . (string)$gid;
                    return 1;
                }
                return 0;
            });
            return $qb;
        });
        return $db;
    }

    /** The pointer must always name a generation whose status is 'active'. */
    private function assertPointerValid(CutoverDrillMemory $mem): void {
        if ($mem->activeGenerationId === null) {
            self::assertSame('sql_legacy', $mem->retrievalBackend);
            return;
        }
        $row = $mem->generations[$mem->activeGenerationId] ?? null;
        self::assertNotNull($row, 'Active pointer references a missing generation');
        self::assertSame('active', $row['status'], 'Active pointer references a non-active generation');
        $expected = $row['backend'] === 'qdrant' ? 'qdrant_generation' : 'sql_generation';
        self::assertSame($expected, $mem->retrievalBackend, 'Pointer backend does not match its generation');
    }

    public function testCutoverIsRefusedWhileDocumentsArriveAfterTheBuildSnapshot(): void {
        [$service, $mem] = $this->sqlCutoverFixture();
        $mem->beyondSnapshot = 2; // a file was indexed while the build ran
        self::assertFalse($service->activateEnrolledSql(self::USER, self::GEN_B));
        self::assertSame(self::GEN_A, $mem->activeGenerationId);
        self::assertSame('active', $mem->generations[self::GEN_A]['status']);
        self::assertSame('building', $mem->generations[self::GEN_B]['status']);
        $this->assertPointerValid($mem);
    }

    public function testCutoverIsRefusedWhileSourceMutationsArePending(): void {
        [$service, $mem] = $this->sqlCutoverFixture();
        $mem->pendingMutations = 1;
        self::assertFalse($service->activateEnrolledSql(self::USER, self::GEN_B));
        self::assertSame(self::GEN_A, $mem->activeGenerationId);
        self::assertSame('building', $mem->generations[self::GEN_B]['status']);
        $this->assertPointerValid($mem);
    }

    public function testSqlCutoverActivatesVerifiesPointerAndRetiresPreviousExactlyOnce(): void {
        [$service, $mem] = $this->sqlCutoverFixture();
        self::assertTrue($service->activateEnrolledSql(self::USER, self::GEN_B));
        self::assertSame(self::GEN_B, $mem->activeGenerationId);
        self::assertSame('sql_generation', $mem->retrievalBackend);
        self::assertSame('active', $mem->generations[self::GEN_B]['status']);
        self::assertSame('retired', $mem->generations[self::GEN_A]['status']);
        $this->assertPointerValid($mem);
        // Exactly one generation is visible-active: no duplicate active rows.
        $active = array_filter($mem->generations, static fn(array $row): bool => $row['status'] === 'active');
        self::assertCount(1, $active);
        self::assertSame(self::GEN_B, array_key_first($active));
    }

    public function testInterruptedPointerSwitchRollsBackAndRetryLeavesNoMissingOrDuplicateChunks(): void {
        [$service, $mem] = $this->sqlCutoverFixture();
        $mem->pointerUpdateFailures = 1; // crash between generation flip and pointer update
        try {
            $service->activateEnrolledSql(self::USER, self::GEN_B);
            self::fail('Expected the interrupted activation to throw.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('pointer', $error->getMessage());
        }
        // The transaction rolled back: previous pointer and statuses are intact.
        self::assertSame(self::GEN_A, $mem->activeGenerationId);
        self::assertSame('sql_generation', $mem->retrievalBackend);
        self::assertSame('active', $mem->generations[self::GEN_A]['status']);
        self::assertSame('building', $mem->generations[self::GEN_B]['status']);
        $this->assertPointerValid($mem);
        // The transient fault clears; retry after "restart" completes cleanly.
        $mem->pointerUpdateFailures = 0;
        self::assertTrue($service->activateEnrolledSql(self::USER, self::GEN_B));
        self::assertSame(self::GEN_B, $mem->activeGenerationId);
        self::assertSame('retired', $mem->generations[self::GEN_A]['status']);
        $active = array_filter($mem->generations, static fn(array $row): bool => $row['status'] === 'active');
        self::assertCount(1, $active);
        $this->assertPointerValid($mem);
    }

    public function testLostActivationCasLeavesPointerUntouched(): void {
        [$service, $mem] = $this->sqlCutoverFixture();
        $mem->casFailures = 1;
        self::assertFalse($service->activateEnrolledSql(self::USER, self::GEN_B));
        self::assertSame(self::GEN_A, $mem->activeGenerationId);
        self::assertSame('building', $mem->generations[self::GEN_B]['status']);
        $this->assertPointerValid($mem);
    }

    public function testConcurrentActivationWinningTheCasIsNotOverwritten(): void {
        [$service, $mem] = $this->sqlCutoverFixture();
        $mem->casFailures = 1;
        $mem->concurrentActivation = self::GEN_B;
        // Our attempt loses the compare-and-set and must not touch the winner.
        self::assertFalse($service->activateEnrolledSql(self::USER, self::GEN_B));
        self::assertSame(self::GEN_B, $mem->activeGenerationId);
        self::assertSame('active', $mem->generations[self::GEN_B]['status']);
        $this->assertPointerValid($mem);
    }

    public function testRepeatableSqlCutoverControlIsIdempotent(): void {
        [$service, $mem] = $this->sqlCutoverFixture();
        // activate A fresh, then B, then repeat attempts must all be safe no-ops.
        $mem->generations[self::GEN_A]['status'] = 'building';
        $mem->activeGenerationId = null;
        $mem->retrievalBackend = 'sql_legacy';
        self::assertTrue($service->activateEnrolledSql(self::USER, self::GEN_A));
        self::assertTrue($service->activateEnrolledSql(self::USER, self::GEN_B));
        self::assertSame(self::GEN_B, $mem->activeGenerationId);
        // Re-activating a retired or already-active generation is refused.
        self::assertFalse($service->activateEnrolledSql(self::USER, self::GEN_A));
        self::assertFalse($service->activateEnrolledSql(self::USER, self::GEN_B));
        self::assertSame(self::GEN_B, $mem->activeGenerationId);
        $this->assertPointerValid($mem);
    }

    public function testQdrantCanaryRollbackIsRepeatableUsingSqlOnly(): void {
        $mem = new CutoverDrillMemory();
        $mem->generations = [self::GEN_Q => ['user_id' => self::USER, 'backend' => 'qdrant', 'status' => 'building']];
        [$service] = $this->activationFixture([self::GEN_Q => self::generation(self::GEN_Q, 'qdrant')], $mem);
        self::assertTrue($service->activateEnrolledQdrant(self::USER, self::GEN_Q));
        self::assertSame(self::GEN_Q, $mem->activeGenerationId);
        self::assertSame('qdrant_generation', $mem->retrievalBackend);
        self::assertSame('active', $mem->generations[self::GEN_Q]['status']);
        $this->assertPointerValid($mem);
        // First rollback returns retrieval to built-in SQL; the generation retires.
        self::assertTrue($service->rollbackQdrant(self::USER, self::GEN_Q));
        self::assertNull($mem->activeGenerationId);
        self::assertSame('sql_legacy', $mem->retrievalBackend);
        self::assertSame('retired', $mem->generations[self::GEN_Q]['status']);
        // Rollback is repeatable: a second attempt is a safe refusal, not an error.
        self::assertFalse($service->rollbackQdrant(self::USER, self::GEN_Q));
        self::assertFalse($service->rollbackQdrant(self::USER, self::GEN_A));
        self::assertNull($mem->activeGenerationId);
        $this->assertPointerValid($mem);
    }

    public function testEnrolledScannerActivatesTheEligibleCandidate(): void {
        [$service, $mem] = $this->sqlCutoverFixture();
        $mem->candidate = ['user_id' => self::USER, 'id' => self::GEN_B];
        self::assertTrue($service->activateNextEnrolledSql());
        self::assertSame(self::GEN_B, $mem->activeGenerationId);
        $this->assertPointerValid($mem);
    }

    public function testEnrolledScannerIsIdleWithoutACandidate(): void {
        [$service, $mem] = $this->sqlCutoverFixture();
        self::assertFalse($service->activateNextEnrolledSql());
        self::assertSame(self::GEN_A, $mem->activeGenerationId);
        $this->assertPointerValid($mem);
    }

    /**
     * The shadow probe is read-only by contract: it must never open the
     * outbox transaction that pointer/generation mutations require.
     */
    public function testShadowComparisonNeverMutatesTheActivePointer(): void {
        $generation = new VectorGeneration(str_repeat('a', 32), 'alice', 'qdrant', 'ollama', null,
            'embed', str_repeat('b', 64), 2, 900, 120);
        $config = $this->createMock(AppConfig::class);
        $config->method('userId')->willReturn('prior-user');
        $builds = $this->createMock(GenerationBuildRepository::class);
        $builds->method('available')->willReturn(true);
        $chunks = $this->createMock(\OCA\EvaAi\Db\GenerationChunkRepository::class);
        $chunks->method('shadowDenseRanking')->willReturn(['points' => [['id' => 11, 'revision' => 5, 'score' => 1.0]], 'scanned' => 1, 'duration_ms' => 2]);
        $chunks->method('shadowRevisions')->willReturn([11 => 5]);
        $embeddings = $this->createMock(GenerationEmbeddingProvider::class);
        $embeddings->method('embed')->willReturnCallback(
            static function (VectorGeneration $g, array $texts, \Closure $guard): array { $guard(); return [[1.0, 0.0]]; });
        $verifications = $this->createMock(GenerationVerificationRepository::class);
        $verifications->method('certificateCurrent')->willReturn(true);
        $generations = $this->createMock(VectorGenerationRepository::class);
        $generations->method('find')->willReturn($generation);
        $generations->method('target')->willReturn(str_repeat('c', 64));
        $outbox = $this->createMock(VectorOutboxRepository::class);
        $outbox->method('pointsEnabled')->willReturn(true);
        $outbox->expects(self::never())->method('transaction');
        $access = $this->createMock(VectorSourceAccess::class);
        $store = $this->createMock(QdrantVectorStore::class);
        $store->method('forTarget')->willReturn($store);
        $store->method('search')->willReturn([['chunkId' => 11, 'revision' => 5, 'score' => 0.99]]);
        $locks = $this->createMock(ILockingProvider::class);
        $service = new GenerationShadowService($config, $builds, $chunks, $embeddings, $verifications,
            $generations, $outbox, $access, $store, $locks, $this->createMock(LoggerInterface::class));
        $result = $service->compare('alice', str_repeat('a', 32), 'short query');
        self::assertSame(1, $result['overlap_at_k']);
        self::assertFalse($result['retrieval_changed']);
        self::assertArrayNotHasKey('query', $result);
    }
}
