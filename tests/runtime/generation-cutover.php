<?php

declare(strict_types=1);

// Opt-in staging drill for GitHub issue #980: generation cutover with a file
// indexed mid-build, verification, activation and repeatable rollback control.
// SQL backend only; Qdrant is never contacted. Everything runs inside one
// outer transaction that is rolled back, so the disposable audit account is
// left untouched.
if (PHP_SAPI !== 'cli' || getenv('EVA_TEST_CUT_OVER') !== '1') {
    throw new RuntimeException('CLI only; explicitly set EVA_TEST_CUT_OVER=1.');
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
$loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
$loader->addPsr4('OCA\\EvaAi\\', dirname(__DIR__, 2) . '/lib/', true);
$loader->register(true);

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
});

use OCA\EvaAi\Db\{Chunk, ChunkMapper, Document, DocumentMapper, GenerationBuildRepository,
    GenerationChunkRepository, GenerationVerificationRepository, VectorGenerationRepository,
    VectorOutboxRepository, VectorOwnerFenceRepository, VectorTargetRepository};
use OCA\EvaAi\Dto\PreparedVectorChunk;
use OCA\EvaAi\Vector\{GenerationActivationService, GenerationVerificationWorker,
    QdrantConnection, QdrantVectorStore, VectorGeneration};

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$elapsed = static function (float $start): string {
    return number_format((hrtime(true) - $start) / 1e9, 3) . 's';
};

$assert(OC::$server->get(OCP\IUserManager::class)->userExists($uid), 'Create the dedicated disposable audit account first.');
$db = OC::$server->get(OCP\IDBConnection::class);
$config = OC::$server->get(OCP\IConfig::class);
$assert(!$db->inTransaction(), 'Unexpected outer transaction.');

$outbox = new VectorOutboxRepository($db);
$owners = new VectorOwnerFenceRepository($db, $outbox);
$generations = new VectorGenerationRepository($db, $outbox, $owners);

// Clean-slate preconditions: no prior generations or builds for this account.
$assert($generations->page($uid) === [], 'Audit account already has vector generations; use a fresh disposable account.');
$q = $db->getQueryBuilder();
$q->selectAlias($q->createFunction('COUNT(*)'), 'n')->from('eva_ai_vec_builds')
    ->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)));
$r = $q->executeQuery();
try { $assert((int)$r->fetchOne() === 0, 'Audit account already has vector builds.'); }
finally { $r->closeCursor(); }
$chunks = new GenerationChunkRepository($db, $outbox, $owners);
$builds = new GenerationBuildRepository($db, $outbox, $owners, $generations);
$verifications = new GenerationVerificationRepository($db, $outbox, $owners, $generations, $builds);
$activation = new GenerationActivationService($db, $outbox, $owners, $generations, $builds, $verifications);
$targets = new VectorTargetRepository($db);
$qdrant = new QdrantVectorStore(new QdrantConnection($config, OC::$server->get(OCP\Security\ICrypto::class),
    OC::$server->get(OCP\Http\Client\IClientService::class), $targets), null);
$verifyWorker = new GenerationVerificationWorker($verifications, $generations, $qdrant);
$documents = OC::$server->get(DocumentMapper::class);
$legacyChunks = OC::$server->get(ChunkMapper::class);
$home = OC::$server->get(OCP\Files\IRootFolder::class)->getUserFolder($uid);

$files = [];
$t0 = hrtime(true);
try {
    $db->beginTransaction();
    $config->setUserValue($uid, 'eva_ai', 'index_enrolled', '1');

    // Canonical source fixture: real file + document + legacy chunks.
    $makeDocument = static function (string $label, string $user) use ($home, $documents, $legacyChunks, &$files): Document {
        $file = $home->newFile('EVA cutover ' . $label . ' ' . bin2hex(random_bytes(3)) . '.txt',
            'Public cutover fixture ' . $label . '.');
        $files[] = $file;
        $document = new Document();
        $document->setUserId($user);
        $document->setFileId($file->getId());
        $document->setPath($file->getName());
        $document->setName($file->getName());
        $document->setSource('files');
        $document->setMime('text/plain');
        $document->setSize($file->getSize());
        $document->setFileMtime($file->getMTime());
        $document->setContentHash(md5('Public cutover fixture ' . $label . '.'));
        $document->setChunkCount(2);
        $document = $documents->insert($document);
        foreach ([0, 1] as $index) {
            $chunk = new Chunk();
            $chunk->setDocumentId($document->getId());
            $chunk->setChunkIndex($index);
            $chunk->setContent('Public cutover fixture ' . $label . ' part ' . $index . '.');
            $chunk->setEmbeddingArray([1, 0, 0]);
            $chunk->setTokenCount(6);
            $chunk->setProvenanceArray([]);
            $legacyChunks->insert($chunk);
        }
        return $document;
    };

    // Fixture vectors (dimension 3) keep the drill independent of any embedding provider.
    $newGeneration = static fn(string $tag): VectorGeneration => new VectorGeneration(
        substr(hash('sha256', 'cutover-' . $tag . '-' . $uid . '-' . bin2hex(random_bytes(8))), 0, 32),
        $uid, 'sql', 'ollama', null, 'cutover-fixture', hash('sha256', 'cutover-endpoint'), 3, 900, 120);

    $stageDocument = static function (array $claim, VectorGeneration $generation, int $documentId) use ($chunks, $builds, $assert): void {
        $snapshot = $chunks->snapshot($claim['user_id'], $documentId);
        $assert($snapshot !== null, 'Canonical snapshot missing for document ' . $documentId);
        $builds->withLease($claim, function () use ($chunks, $builds, $claim, $generation, $snapshot, $documentId): void {
            foreach ([0, 1] as $index) {
                $chunks->putBuildingChunk($generation, $claim['target_hash'], $snapshot,
                    new PreparedVectorChunk($index, 'Public cutover fixture chunk ' . $index . ' of document ' . $documentId . '.', [1, 0, 0], 6));
            }
            $builds->completeDocument($claim, $documentId, $snapshot->stamp, hash('sha256', 'plan-' . $documentId), 2);
            $builds->checkpoint($claim, ['after_document_id' => $documentId, 'document_id' => 0,
                'chunk_cursor' => 0, 'plan_hash' => null]);
        });
    };

    $finishBuild = static function (array $claim) use ($builds): void {
        $builds->withLease($claim, static fn() => $builds->checkpoint($claim,
            ['status' => 'staged', 'lease_token' => null, 'lease_until' => 0]));
    };

    $verifyUntil = static function (string $user, string $id, int $maxRuns = 40) use ($verifications, $verifyWorker, $assert): void {
        $last = [];
        for ($i = 0; $i < $maxRuns; $i++) {
            if ($verifications->certificateCurrent($user, $id)) return;
            $last = $verifyWorker->run();
            $row = $verifications->find($user, $id);
            if ($row !== null && $row['status'] === 'failed') break;
            usleep(20000);
        }
        $assert($verifications->certificateCurrent($user, $id),
            'Generation ' . $id . ' was not verified: ' . json_encode($last));
    };

    $visibleChunks = static function (string $generationId) use ($db): array {
        $q = $db->getQueryBuilder();
        $q->select('document_id', 'chunk_index', 'vector_state')->from('eva_ai_chunks')
            ->where($q->expr()->eq('vector_generation_id', $q->createNamedParameter($generationId)))
            ->orderBy('document_id', 'ASC')->addOrderBy('chunk_index', 'ASC');
        $r = $q->executeQuery();
        try { return $r->fetchAll(); } finally { $r->closeCursor(); }
    };

    // --- Generation A: clean build, verify, activate -------------------------
    $t = hrtime(true);
    $doc1 = $makeDocument('alpha', $uid);
    $doc1Id = (int)$doc1->getId();
    $genA = $newGeneration('A');
    $generations->create($genA);
    $target = VectorGenerationRepository::sqlTargetHash();
    $builds->start($uid, $genA->id, $target);
    $claimA = $builds->claim(time());
    $assert($claimA !== null && $claimA['generation_id'] === $genA->id, 'Build claim for generation A failed.');
    $stageDocument($claimA, $genA, $doc1Id);
    $finishBuild($claimA);
    $assert(($builds->find($uid, $genA->id)['status'] ?? null) === 'staged', 'Generation A build did not stage.');
    $verifications->start($uid, $genA->id);
    $verifyUntil($uid, $genA->id);
    $assert($activation->activateEnrolledSql($uid, $genA->id), 'Activation of generation A refused.');
    $assert($generations->activeGenerationId($uid) === $genA->id, 'Active pointer does not name generation A.');
    $assert($generations->activeGenerationForUser($uid)?->id === $genA->id, 'Enrolled active generation lookup failed for A.');
    echo 'generation A built, verified, activated (' . $elapsed($t) . ", doc1 id=$doc1Id)\n";

    // --- Generation B: a file is indexed while the build is in flight --------
    $t = hrtime(true);
    $genB = $newGeneration('B');
    $generations->create($genB);
    $builds->start($uid, $genB->id, $target);
    // Concurrent indexing: document 2 arrives after the build snapshot (upper_document_id).
    $doc2 = $makeDocument('beta', $uid);
    $doc2Id = (int)$doc2->getId();
    $claimB = $builds->claim(time());
    $assert($claimB !== null && $claimB['generation_id'] === $genB->id, 'Build claim for generation B failed.');
    $assert($claimB['upper_document_id'] === $doc1Id, 'Build B snapshot should cover only document 1.');
    $stageDocument($claimB, $genB, $doc1Id);
    $finishBuild($claimB);
    echo 'generation B staged pre-concurrent-doc (' . $elapsed($t) . ", doc2 id=$doc2Id)\n";

    // Verification must requeue the build rather than certify a stale snapshot.
    $verifications->start($uid, $genB->id);
    $requeued = false;
    for ($i = 0; $i < 40 && !$requeued; $i++) {
        $stats = $verifyWorker->run();
        $requeued = $stats['requeued'] === true;
        usleep(20000);
    }
    $assert($requeued, 'Verification did not requeue the build for the late source.');
    $buildRow = $builds->find($uid, $genB->id);
    $assert($buildRow !== null && $buildRow['status'] === 'queued' && $buildRow['upper_document_id'] === $doc2Id,
        'Late-source requeue did not reopen the build for document 2.');
    echo 'verification requeued build for late source (' . $elapsed($t) . ")\n";

    $claimB2 = $builds->claim(time());
    $assert($claimB2 !== null && $claimB2['generation_id'] === $genB->id, 'Requeued build claim failed.');
    $stageDocument($claimB2, $genB, $doc2Id);
    $finishBuild($claimB2);
    $verifications->start($uid, $genB->id);
    $verifyUntil($uid, $genB->id);
    $assert($activation->activateEnrolledSql($uid, $genB->id), 'Activation of generation B refused.');
    echo 'generation B rebuilt, verified, activated (' . $elapsed($t) . ")\n";

    // --- Cutover assertions ---------------------------------------------------
    $assert($generations->activeGenerationId($uid) === $genB->id, 'Pointer did not move to generation B.');
    $assert($generations->activeGenerationForUser($uid)?->id === $genB->id, 'Enrolled active lookup failed after cutover.');
    $assert($generations->status($uid, $genA->id) === 'retired', 'Previous generation A was not retired.');
    $assert($generations->status($uid, $genB->id) === 'active', 'Generation B is not active.');

    $visible = $visibleChunks($genB->id);
    $assert(count($visible) === 4, 'Expected 4 visible chunks for generation B, got ' . count($visible));
    $keys = array_map(static fn(array $row): string => $row['document_id'] . ':' . $row['chunk_index'], $visible);
    $assert(count(array_unique($keys)) === count($keys), 'Duplicate visible chunks after cutover.');
    foreach ($visible as $row) {
        $assert(in_array((int)$row['document_id'], [$doc1Id, $doc2Id], true), 'Chunk points at an unexpected document.');
        $assert($row['vector_state'] === 'ready', 'Visible SQL chunk is not ready.');
    }
    echo 'cutover visibility ok: 4 chunks, 2 documents, no duplicates (' . $elapsed($t) . ")\n";

    // --- Repeatable rollback/control refusals (SQL only, no Qdrant) -----------
    $t = hrtime(true);
    $assert(!$activation->activateEnrolledSql($uid, $genB->id), 'Re-activating an active generation must refuse.');
    $assert(!$activation->activateEnrolledSql($uid, $genA->id), 'Re-activating a retired generation must refuse.');
    $assert(!$activation->rollbackQdrant($uid, $genB->id), 'SQL rollback control must refuse a SQL generation.');
    $assert($generations->activeGenerationId($uid) === $genB->id, 'Pointer changed during refused rollback attempts.');
    $assert($generations->activeGenerationForUser($uid)?->id === $genB->id, 'Active lookup broke after refused rollbacks.');
    echo 'rollback/control refusals repeatable (' . $elapsed($t) . ")\n";

    echo "PASS: SQL-only cutover drill — concurrent mid-build indexing forced a verified requeue, activation moved the pointer exactly once, previous generation retired, 4 visible chunks across 2 documents with no duplicates, and repeat refused activations/rollbacks. Total " . $elapsed($t0) . ".\n";
    echo "Interrupted-activation rollback and CAS-loss coverage lives in tests/GenerationCutoverRehearsalTest.php; this drill does not inject mid-transaction faults.\n";
} finally {
    while ($db->inTransaction()) $db->rollBack();
    foreach ($files as $file) {
        try { $file->delete(); } catch (\Throwable) {}
    }
}
echo "Outer fixture transaction rolled back; audit account state unchanged.\n";
