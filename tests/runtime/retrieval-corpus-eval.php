<?php

declare(strict_types=1);

// Standalone CLI for the frozen multilingual retrieval corpus (Issue #979).
// No Nextcloud, network or inference server is required.
//
// Usage:
//   php tests/runtime/retrieval-corpus-eval.php                 Validate corpus + print stats (JSON on stdout)
//   php tests/runtime/retrieval-corpus-eval.php --write-manifest  Regenerate manifest hashes after editing fixtures
//   php tests/runtime/retrieval-corpus-eval.php --check          Same as default; explicit name for scripts
//
// The real hybrid/dense comparison against live backends is covered by the
// PHPUnit test tests/RetrievalCorpusEvaluationTest.php (deterministic
// embedding stand-in) and, for production snapshots, by the explicit OCC
// benchmark flow documented in docs/RETRIEVAL-BENCHMARK.md.

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require dirname(__DIR__) . '/../vendor/autoload.php';

use OCA\EvaAi\Tests\Support\RetrievalCorpusFixture;

$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check', '--write-manifest', '-h', '--help'], true)) {
    fwrite(STDERR, "Unknown argument: {$mode}\n");
    exit(2);
}
if ($mode === '-h' || $mode === '--help') {
    fwrite(STDOUT, "Usage: php tests/runtime/retrieval-corpus-eval.php [--check|--write-manifest]\n");
    exit(0);
}

try {
    if ($mode === '--write-manifest') {
        $manifest = RetrievalCorpusFixture::writeManifest();
        fwrite(STDERR, sprintf(
            "manifest.json updated: %d files, corpus_sha256=%s\n",
            count($manifest['files'] ?? []),
            substr((string)$manifest['corpus_sha256'], 0, 16)
        ));
        exit(0);
    }

    $corpus = RetrievalCorpusFixture::load();

    $byLanguage = ['de' => 0, 'en' => 0, 'mixed' => 0];
    $byKind = [];
    foreach ($corpus['documents'] as $doc) {
        $byLanguage[$doc['language']] = ($byLanguage[$doc['language']] ?? 0) + 1;
        $byKind[$doc['kind']] = ($byKind[$doc['kind']] ?? 0) + 1;
    }
    $byCategory = [];
    foreach ($corpus['queries'] as $q) {
        $byCategory[$q['category']] = ($byCategory[$q['category']] ?? 0) + 1;
    }

    $report = [
        'status' => 'ok',
        'corpus_version' => $corpus['manifest']['corpus_version'] ?? null,
        'corpus_sha256' => $corpus['corpus_sha256'],
        'queries_sha256' => $corpus['queries_sha256'],
        'embedding_space' => $corpus['manifest']['embedding_space'] ?? null,
        'documents' => count($corpus['documents']),
        'documents_by_language' => $byLanguage,
        'documents_by_kind' => $byKind,
        'queries' => count($corpus['queries']),
        'queries_by_category' => $byCategory,
        'files_hashed' => count($corpus['manifest']['files'] ?? []),
        'note' => 'Integrity check only. Run vendor/bin/phpunit --bootstrap tests/bootstrap.php tests/RetrievalCorpusEvaluationTest.php for the metric evaluation.',
    ];
    fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit($mode === '--write-manifest' ? 1 : 1);
}
