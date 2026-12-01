<?php

declare(strict_types=1);

// Opt-in SQL retrieval scaling baseline (issue #978). Seeds a deterministic
// synthetic corpus for a dedicated disposable benchmark account, runs the
// real Searcher retrieval path with frozen query vectors, and emits a
// machine-readable JSON report with per-stage p50/p95/p99, rows scanned,
// memory and CPU. Never contacts an embedding provider: query vectors are
// frozen, so embedding_ms measures only local preparation.
//
//   EVA_BENCH=1 NEXTCLOUD_ROOT=/path/to/nextcloud \
//   EVA_BENCH_USER=eva-bench-01 EVA_BENCH_SIZES=1000,10000 \
//   php tests/runtime/retrieval-baseline.php --phase=all
//
// Phases: all (default), seed, measure, cleanup, report, measure-worker
// (internal; spawned by --workers=N). See docs/RETRIEVAL-BENCHMARK.md.

if (PHP_SAPI !== 'cli' || getenv('EVA_BENCH') !== '1') {
    throw new RuntimeException('CLI only; explicitly set EVA_BENCH=1.');
}
$root = getenv('NEXTCLOUD_ROOT');
$uid = getenv('EVA_BENCH_USER');
if (!$root || !is_file($root . '/occ') || !$uid
    || (!str_starts_with($uid, 'eva-bench-') && !str_starts_with($uid, 'eva-runtime-audit-'))) {
    throw new RuntimeException('Set NEXTCLOUD_ROOT and EVA_BENCH_USER to a dedicated disposable account (eva-bench-* or eva-runtime-audit-*).');
}
define('OC_CONSOLE', 1);
$_SERVER['SCRIPT_FILENAME'] = $root . '/occ';
$_SERVER['SCRIPT_NAME'] = '/occ';
chdir($root);
require $root . '/lib/base.php';

// The class under test is new; when the installed app predates it, load the
// repository copy (same pattern as generation-build.php).
if (!class_exists(\OCA\EvaAi\Service\RetrievalBaseline::class)) {
    $loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
    $loader->addPsr4('OCA\\EvaAi\\', dirname(__DIR__, 2) . '/lib/', true);
    $loader->register(true);
}

use OCA\EvaAi\Db\{ChunkMapper, Document};
use OCA\EvaAi\Service\{AppConfig, RetrievalBaseline, Searcher, TraceContext};
use OCP\DB\QueryBuilder\IQueryBuilder;

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    foreach ($error->getTrace() as $frame) {
        fwrite(STDERR, ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '')
            . ' at ' . ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? 0) . PHP_EOL);
    }
    exit(1);
});
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// ---- configuration -------------------------------------------------------

$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/D', $arg, $m) === 1) {
        $args[$m[1]] = $m[2] ?? true;
    }
}
$phase = (string)($args['phase'] ?? 'all');
$assert(in_array($phase, ['all', 'seed', 'measure', 'cleanup', 'report', 'measure-worker', 'dry-run'], true), 'Unknown --phase.');
$sizeArg = isset($args['size']) ? (int)$args['size'] : null;
$workers = max(1, (int)($args['workers'] ?? (getenv('EVA_BENCH_WORKERS') ?: 1)));
$workerSlot = max(0, (int)($args['worker-slot'] ?? 0));

$envInt = static function (string $name, int $default, int $min, int $max): int {
    $value = getenv($name);
    if ($value === false || $value === '') return $default;
    $parsed = (int)$value;
    return max($min, min($max, $parsed));
};
$benchDir = rtrim((string)(getenv('EVA_BENCH_DIR') ?: sys_get_temp_dir() . '/eva-retrieval-baseline'), '/');
$sizesEnv = (string)(getenv('EVA_BENCH_SIZES') ?: '1000');
$sizes = [];
foreach (explode(',', $sizesEnv) as $part) {
    $n = (int)trim($part);
    if ($n > 0) $sizes[] = $n;
}
$assert($sizes !== [], 'EVA_BENCH_SIZES must list at least one positive size.');
if ($sizeArg !== null) $sizes = [$sizeArg];
$queries = $envInt('EVA_BENCH_QUERIES', 24, 1, 1000);
$dimension = $envInt('EVA_BENCH_DIM', 128, 1, 16384);
$seed = $envInt('EVA_BENCH_SEED', 978, 0, 2147483647);
$chunksPerDoc = $envInt('EVA_BENCH_CHUNKS_PER_DOC', 50, 1, 5000);
$keepData = getenv('EVA_BENCH_KEEP') === '1';
$reportPath = (string)(getenv('EVA_BENCH_REPORT') ?: $benchDir . '/report.json');
$embeddingFormat = (string)(getenv('EVA_BENCH_EMBEDDING_FORMAT') ?: 'json');
$assert(in_array($embeddingFormat, ['json', 'compact'], true), 'EVA_BENCH_EMBEDDING_FORMAT must be json or compact.');

$stateFile = $benchDir . '/state.json';
$resultsDir = $benchDir . '/results';

if ($phase === 'dry-run' || isset($args['dry-run'])) {
    echo "Dry run: user=$uid root=$root dir=$benchDir\n";
    echo 'sizes=' . implode(',', $sizes) . " queries=$queries workers=$workers dim=$dimension seed=$seed chunks/doc=$chunksPerDoc format=$embeddingFormat\n";
    echo 'No database writes performed.\n';
    exit(0);
}

// ---- bootstrap -----------------------------------------------------------

$user = OC::$server->get(OCP\IUserManager::class)->get($uid);
$assert($user !== null, 'Create the dedicated benchmark account first.');
$db = OC::$server->get(OCP\IDBConnection::class);
$chunks = OC::$server->get(ChunkMapper::class);
$searcher = OC::$server->get(Searcher::class);
$trace = OC::$server->get(TraceContext::class);
$config = OC::$server->get(AppConfig::class);
$previousUser = $config->userId();
$config->setUserId($uid);

// The benchmark user must not have an active vector generation; the SQL
// legacy path is the subject of issue #978.
$assert($searcher->effectiveBackendForUser($uid) === 'sql_legacy',
    'Benchmark user must resolve to the sql_legacy backend; disable or finish vector generations first.');

// ---- state ---------------------------------------------------------------

$loadState = static function () use ($stateFile, $uid): array {
    if (!is_file($stateFile)) return ['version' => 1, 'user' => $uid, 'sizes' => []];
    $state = json_decode((string)file_get_contents($stateFile), true, 64, JSON_THROW_ON_ERROR);
    $assert(is_array($state) && ($state['user'] ?? null) === $uid, 'State file belongs to a different user; use a fresh EVA_BENCH_DIR.');
    $state['sizes'] = is_array($state['sizes'] ?? null) ? $state['sizes'] : [];
    return $state;
};
$saveState = static function (array $state) use ($stateFile, $benchDir): void {
    if (!is_dir($benchDir)) mkdir($benchDir, 0700, true);
    $tmp = $stateFile . '.tmp.' . getmypid();
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    rename($tmp, $stateFile);
};

// ---- corpus seeding --------------------------------------------------------

$seedSize = static function (int $size) use ($db, $loadState, $saveState, $uid, $chunksPerDoc, $dimension, $seed, $embeddingFormat, $assert): void {
    $state = $loadState();
    $entry = $state['sizes'][(string)$size] ?? null;
    if (is_array($entry) && empty($entry['cleaned'])) {
        echo "size=$size already seeded; skipping (run --phase=cleanup first to reseed).\n";
        return;
    }
    $docCount = (int)ceil($size / $chunksPerDoc);
    $started = microtime(true);
    // Documents first so chunks can reference real parent rows. file_id uses
    // a dedicated synthetic range so seeded rows are identifiable.
    for ($base = 0; $base < $docCount; $base += 250) {
        $batch = [];
        $limit = min(250, $docCount - $base);
        for ($i = 0; $i < $limit; $i++) {
            $docIndex = $base + $i;
            $batch[] = [
                'user_id' => $uid,
                'file_id' => 900000000 + $docIndex,
                'path' => 'Bench/bench-doc-' . $docIndex . '.txt',
                'name' => 'bench-doc-' . $docIndex . '.txt',
                'source' => Document::SOURCE_FILES,
                'mime' => 'text/plain',
                'size' => $chunksPerDoc * 700,
                'file_mtime' => 1700000000 + $docIndex,
                'content_hash' => hash('sha256', 'eva-bench-doc-' . $docIndex),
                'chunk_count' => min($chunksPerDoc, $size - $docIndex * $chunksPerDoc),
                'indexed_at' => null,
            ];
        }
        $db->insert('eva_ai_documents', $batch);
    }
    // Resolve inserted document ids by their deterministic file_id range.
    $qb = $db->getQueryBuilder();
    $qb->select('id', 'file_id')->from('eva_ai_documents')
        ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
        ->andWhere($qb->expr()->gte('file_id', $qb->createNamedParameter(900000000, IQueryBuilder::PARAM_INT)))
        ->andWhere($qb->expr()->lt('file_id', $qb->createNamedParameter(900000000 + $docCount, IQueryBuilder::PARAM_INT)))
        ->orderBy('file_id', 'ASC');
    $result = $qb->executeQuery();
    try { $rows = $result->fetchAll(); } finally { $result->closeCursor(); }
    $assert(count($rows) === $docCount, 'Seeded document count mismatch for size ' . $size);
    $fileToDoc = [];
    foreach ($rows as $row) $fileToDoc[(int)$row['file_id']] = (int)$row['id'];
    $assert(count($fileToDoc) === $docCount, 'Duplicate seeded file ids.');

    $global = 0;
    $inserted = 0;
    for ($docIndex = 0; $docIndex < $docCount; $docIndex++) {
        $docId = $fileToDoc[900000000 + $docIndex];
        $inDoc = min($chunksPerDoc, $size - $global);
        $chunkBatch = [];
        for ($i = 0; $i < $inDoc; $i++, $global++) {
            $vector = RetrievalBaseline::embedding($global, $dimension, $seed);
            $stored = $embeddingFormat === 'compact'
                ? \OCA\EvaAi\Vector\VectorEmbeddingCodec::encode($vector)
                : json_encode($vector, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            $chunkBatch[] = [
                'document_id' => $docId,
                'chunk_index' => $i,
                'content' => RetrievalBaseline::chunkText($global, $seed),
                'embedding' => $stored,
                'token_count' => 96,
                'provenance' => '{}',
                'vector_norm' => 1.0,
                'lexical_indexed' => 0,
            ];
            if (count($chunkBatch) >= 250 || $global >= $size) {
                $db->insert('eva_ai_chunks', $chunkBatch);
                $inserted += count($chunkBatch);
                $chunkBatch = [];
            }
        }
    }
    $assert($inserted === $size, 'Seeded chunk count mismatch.');
    $state['sizes'][(string)$size] = [
        'document_ids' => array_values($fileToDoc),
        'chunk_count' => $inserted,
        'recipe_hash' => RetrievalBaseline::recipeHash($size, $dimension, $seed, $chunksPerDoc),
        'seeded_at' => gmdate('c'),
    ];
    $saveState($state);
    printf("seeded size=%d docs=%d chunks=%d in %.1fs recipe=%s\n",
        $size, $docCount, $inserted, microtime(true) - $started,
        substr((string)$state['sizes'][(string)$size]['recipe_hash'], 0, 16));
};

$cleanupSize = static function (int $size) use ($db, $loadState, $saveState, $chunks, $keepData, $uid, $assert): void {
    $state = $loadState();
    $entry = $state['sizes'][(string)$size] ?? null;
    if (!is_array($entry) || !empty($entry['cleaned'])) { echo "size=$size: nothing seeded.\n"; return; }
    if ($keepData) { echo "size=$size: EVA_BENCH_KEEP=1, leaving data in place.\n"; return; }
    $docIds = array_map('intval', (array)($entry['document_ids'] ?? []));
    $started = microtime(true);
    foreach (array_chunk($docIds, 500) as $batch) {
        $qb = $db->getQueryBuilder();
        $qb->delete('eva_ai_chunks')->where($qb->expr()->in('document_id',
            $qb->createNamedParameter($batch, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
        $qb = $db->getQueryBuilder();
        $qb->delete('eva_ai_documents')->where($qb->expr()->in('id',
            $qb->createNamedParameter($batch, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
    }
    $remaining = $chunks->countForUser($uid);
    $state['sizes'][(string)$size] = [
        'chunk_count' => (int)($entry['chunk_count'] ?? 0),
        'recipe_hash' => $entry['recipe_hash'] ?? null,
        'cleaned' => true,
        'cleaned_at' => gmdate('c'),
    ];
    $saveState($state);
    printf("cleaned size=%d docs=%d in %.1fs; benchmark user chunk count now %d\n",
        $size, count($docIds), microtime(true) - $started, $remaining);
};
// ---- measurement -----------------------------------------------------------

$runWorker = static function (int $size, int $slot, int $workerCount) use (
    $searcher, $trace, $chunks, $uid, $queries, $dimension, $seed, $resultsDir, $assert
): void {
    if (!is_dir($resultsDir)) mkdir($resultsDir, 0700, true);
    $out = $resultsDir . '/size-' . $size . '-w' . $slot . '.jsonl';
    $file = fopen($out, 'wb');
    $assert(is_resource($file), 'Cannot open results file ' . $out);
    $texts = RetrievalBaseline::queryTexts();
    $vector = RetrievalBaseline::queryEmbedding($dimension, $seed);
    // Retrieval scans every chunk the user owns; measuring a size requires it
    // to be the only seeded corpus, otherwise rows_scanned reflects the sum.
    $indexed = $chunks->countForUser($uid);
    $assert($indexed === $size, 'Expected exactly ' . $size . ' indexed chunks for the benchmark user, found ' . $indexed
        . '; seed and measure one size at a time.');
    $cpuPrev = null;
    $executed = 0;
    for ($i = $slot; $i < $queries; $i += $workerCount) {
        $text = $texts[$i % count($texts)] . ' bench-query-' . $i;
        // TraceContext accepts exactly 32 lowercase hex chars.
        $traceId = substr(hash('sha256', 'eva-bench|' . $size . '|' . $slot . '|' . $i), 0, 32);
        $measurements = null;
        $trace->run(static function () use ($searcher, $uid, $text, $vector, $trace, &$measurements): void {
            $searcher->searchWithQueryVector($uid, $text, 20, $vector, null);
            // Consume inside run(): run() restores (clears) measurements on exit.
            $measurements = $trace->consumeRetrievalMeasurements();
        }, $traceId);
        $assert($measurements !== null, 'TraceContext did not capture retrieval measurements for query ' . $i
            . '; verify TraceContext is injected into Searcher.');
        $row = [
            'chunks' => $size,
            'phase' => $executed === 0 ? 'cold' : 'warm',
            'worker' => $slot,
            'query_index' => $i,
            'backend' => $measurements['backend'] ?? 'unknown',
            'embedding_provider' => $measurements['embedding_provider'] ?? 'unknown',
            'query_vector_mode' => $measurements['query_vector_mode'] ?? 'frozen',
            'dense_enabled' => $measurements['dense_enabled'] ?? null,
            'index_chunks' => $measurements['index_chunks'] ?? null,
            'results' => $measurements['results'] ?? null,
            'failed' => $measurements['failed'] ?? null,
            'measurements_missing' => $measurements === null ? 1 : 0,
            'memory_current_bytes' => memory_get_usage(true),
            'peak_memory_bytes' => memory_get_peak_usage(true),
        ];
        if (function_exists('getrusage')) {
            $ru = getrusage();
            $cpu = ($ru['ru_utime.tv_sec'] + $ru['ru_utime.tv_usec'] / 1e6)
                + ($ru['ru_stime.tv_sec'] + $ru['ru_stime.tv_usec'] / 1e6);
            $row['cpu_ms'] = $cpuPrev === null ? null : ($cpu - $cpuPrev) * 1000.0;
            $cpuPrev = $cpu;
            $row['maxrss_kb'] = $ru['ru_maxrss'] ?? null;
        }
        foreach (['count_ms', 'embedding_ms', 'candidates_ms', 'hydrate_ms', 'scope_ms', 'ranking_ms', 'total_ms'] as $stage) {
            $value = $measurements[$stage] ?? null;
            $row[$stage] = is_numeric($value) ? (float)$value : null;
        }
        $row['dense_sql_rows_scanned'] = $measurements['dense_sql_rows_scanned'] ?? null;
        fwrite($file, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        $executed++;
    }
    fclose($file);
    printf("worker slot=%d size=%d executed=%d indexed_chunks=%d out=%s\n",
        $slot, $size, $executed, $chunks->countForUser($uid), $out);
};

$measureSize = static function (int $size) use ($runWorker, $workers, $workerSlot, $phase, $resultsDir, $assert): void {
    // Drop stale per-worker result files so a rerun with fewer workers cannot
    // mix old rows into the report.
    if (is_dir($resultsDir)) {
        foreach (glob($resultsDir . '/size-' . $size . '-w*.jsonl') ?: [] as $stale) @unlink($stale);
    }
    if ($phase === 'measure-worker') {
        $runWorker($size, $workerSlot, $workers);
        return;
    }
    if ($workers <= 1) {
        $runWorker($size, 0, 1);
        return;
    }
    // True concurrency needs separate PHP processes (one Nextcloud bootstrap
    // per worker); a single PHP process cannot interleave DB queries.
    $self = __FILE__;
    $procs = [];
    for ($slot = 0; $slot < $workers; $slot++) {
        $cmd = [PHP_BINARY, $self, '--phase=measure-worker', '--size=' . $size,
            '--worker-slot=' . $slot, '--workers=' . $workers];
        $procs[$slot] = proc_open($cmd,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', 'php://stdout', 'a'], 2 => ['file', 'php://stderr', 'a']],
            $pipes);
        $assert(is_resource($procs[$slot]), 'Failed to spawn benchmark worker ' . $slot);
    }
    $failed = false;
    foreach ($procs as $slot => $proc) {
        $code = proc_close($proc);
        if ($code !== 0) { fwrite(STDERR, "worker $slot exited with $code\n"); $failed = true; }
    }
    $assert(!$failed, 'One or more benchmark workers failed.');
};

// ---- report -----------------------------------------------------------------

$hardware = static function (): array {
    $cpu = '';
    if (is_readable('/proc/cpuinfo')) {
        foreach (file('/proc/cpuinfo', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (str_starts_with($line, 'model name')) { $cpu = trim((string)substr($line, strpos($line, ':') + 1)); break; }
        }
    }
    $mem = '';
    if (is_readable('/proc/meminfo')) {
        foreach (file('/proc/meminfo', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (str_starts_with($line, 'MemTotal:')) { $mem = trim((string)substr($line, 9)); break; }
        }
    }
    return [
        'php' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'uname' => php_uname('a'),
        'cpu_model' => $cpu !== '' ? $cpu : 'unavailable',
        'memory_total' => $mem !== '' ? $mem : 'unavailable',
        'dbtype' => (string)OC::$server->get(OCP\IConfig::class)->getSystemValue('dbtype', 'unknown'),
        'operator_notes' => (string)(getenv('EVA_BENCH_HARDWARE') ?: ''),
    ];
};

$report = static function () use ($loadState, $resultsDir, $reportPath, $queries, $workers, $dimension, $seed, $chunksPerDoc, $embeddingFormat, $hardware, $sizes, $uid, $assert): void {
    $state = $loadState();
    $wanted = array_map('intval', array_keys($state['sizes']));
    if ($wanted === []) $wanted = $sizes;
    $rows = [];
    $spans = [];
    if (is_dir($resultsDir)) {
        foreach (glob($resultsDir . '/size-*.jsonl') ?: [] as $file) {
            if (preg_match('/size-(\d+)-w\d+\.jsonl$/D', basename($file), $m) !== 1) continue;
            $size = (int)$m[1];
            if (!in_array($size, $wanted, true)) continue;
            $handle = fopen($file, 'rb');
            $assert(is_resource($handle), 'Cannot read ' . $file);
            try {
                while (($line = fgets($handle)) !== false) {
                    if (trim($line) === '') continue;
                    $row = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
                    $assert(is_array($row), 'Malformed result row in ' . $file);
                    $rows[] = $row;
                }
            } finally { fclose($handle); }
            $mt = filemtime($file);
            if ($mt !== false) {
                $spans[$size]['min'] = min($spans[$size]['min'] ?? $mt, $mt);
                $spans[$size]['max'] = max($spans[$size]['max'] ?? $mt, $mt);
            }
        }
    }
    $groups = [];
    foreach ($rows as $row) $groups[(int)($row['chunks'] ?? 0)][] = $row;
    ksort($groups, SORT_NUMERIC);
    $perSize = [];
    foreach ($groups as $size => $group) {
        // Span between first and last result-file mtime approximates wall time;
        // per-query CPU and instrumented stage timings are the primary evidence.
        $wall = isset($spans[$size]) ? max(0.001, (float)($spans[$size]['max'] - $spans[$size]['min'])) : 0.0;
        $summary = RetrievalBaseline::summarize($group, $wall);
        $peak = 0; $maxRss = 0; $cpuTotal = 0.0; $cpuCount = 0; $missing = 0;
        foreach ($group as $row) {
            $peak = max($peak, (int)($row['peak_memory_bytes'] ?? 0));
            $maxRss = max($maxRss, (int)($row['maxrss_kb'] ?? 0));
            if (isset($row['cpu_ms']) && is_numeric($row['cpu_ms'])) { $cpuTotal += (float)$row['cpu_ms']; $cpuCount++; }
            $missing += (int)($row['measurements_missing'] ?? 0);
        }
        $summary['peak_memory_bytes'] = $peak;
        $summary['max_rss_kb'] = $maxRss > 0 ? $maxRss : null;
        $summary['cpu_ms_total'] = $cpuCount > 0 ? $cpuTotal : null;
        $summary['measurements_missing'] = $missing;
        $summary['workers_observed'] = count(array_unique(array_map(static fn(array $r): int => (int)($r['worker'] ?? -1), $group)));
        $perSize[(string)$size] = $summary;
    }
    ksort($perSize, SORT_NUMERIC);
    $corpus = [];
    foreach ($state['sizes'] as $size => $entry) {
        $corpus[(string)$size] = [
            'chunk_count' => (int)($entry['chunk_count'] ?? 0),
            'recipe_sha256' => $entry['recipe_hash'] ?? null,
            'cleaned' => !empty($entry['cleaned']),
        ];
    }
    $document = [
        'version' => 1,
        'issue' => 978,
        'generated_at' => gmdate('c'),
        'user' => $uid,
        'config' => [
            'queries_per_size' => $queries,
            'concurrency_workers' => $workers,
            'concurrency_model' => $workers > 1 ? 'parallel_cli_processes' : 'single_process',
            'dimension' => $dimension,
            'seed' => $seed,
            'chunks_per_doc' => $chunksPerDoc,
            'embedding_format' => $embeddingFormat,
            'query_vector_mode' => 'frozen',
            'cold_definition' => 'first query of each worker process; OS page-cache state not controlled',
        ],
        'corpus' => $corpus,
        'hardware' => $hardware(),
        'results' => $perSize,
        'notes' => [
            'Retrieval stage timings come from TraceContext/Searcher instrumentation (count, embedding, candidates, hydrate, scope, ranking, total).',
            'dense_sql_rows_scanned is the Searcher-reported number of chunk rows scanned for dense scoring.',
            'memory_current_bytes is per-process PHP usage after each query; peak_memory_bytes is the worker process peak; max_rss_kb is the OS peak RSS.',
            'cpu_ms is per-query process CPU delta via getrusage when available.',
            'Latency percentiles are nearest-rank over all queries of a phase across workers.',
            'No live baseline numbers are claimed by this harness; fill docs/RETRIEVAL-BENCHMARK.md after running on representative hardware.',
        ],
    ];
    if (!is_dir(dirname($reportPath))) mkdir(dirname($reportPath), 0700, true);
    file_put_contents($reportPath, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    echo "report=$reportPath queries=" . count($rows) . "\n";
    foreach ($perSize as $size => $summary) {
        foreach ($summary['groups'] as $group) {
            $total = $group['stages']['total_ms'] ?? null;
            printf("size=%s phase=%s n=%d total_p50=%s total_p95=%s total_p99=%s rows_scanned_mean=%s peak_mem=%dMB\n",
                $size, $group['phase'], $group['queries'],
                $total === null ? 'n/a' : round($total['p50_ms'], 2),
                $total === null ? 'n/a' : round($total['p95_ms'], 2),
                $total === null ? 'n/a' : round($total['p99_ms'], 2),
                $group['rows_scanned_mean'] === null ? 'n/a' : round($group['rows_scanned_mean'], 1),
                intdiv($summary['peak_memory_bytes'], 1048576));
        }
    }
};

// ---- dispatch ----------------------------------------------------------------

try {
    if ($phase === 'seed') {
        foreach ($sizes as $size) $seedSize($size);
    } elseif ($phase === 'measure' || $phase === 'measure-worker') {
        foreach ($sizes as $size) $measureSize($size);
    } elseif ($phase === 'cleanup') {
        foreach ($sizes as $size) $cleanupSize($size);
    } elseif ($phase === 'report') {
        $report();
    } else {
        // all: seed -> measure -> cleanup -> report per size keeps peak memory bounded.
        foreach ($sizes as $size) {
            $seedSize($size);
            $measureSize($size);
            $cleanupSize($size);
        }
        $report();
    }
} finally {
    $config->setUserId($previousUser);
}
echo "done.\n";
