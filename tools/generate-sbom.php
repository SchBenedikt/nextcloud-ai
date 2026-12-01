<?php

declare(strict_types=1);

/**
 * Generate a CycloneDX 1.5 SBOM for the EVA release archive (issue #987).
 *
 * Reads the lockfiles that ship inside the release tree — composer.lock for
 * the production PHP dependencies (composer install --no-dev) and
 * package-lock.json for the production npm dependencies bundled by webpack —
 * and emits a deterministic machine-readable bill of materials. No network
 * access and no timestamps, so the same inputs always produce the same file.
 *
 * Usage:
 *   php tools/generate-sbom.php --root=release/eva_ai --out=eva_ai-1.2.3.sbom.cdx.json
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "generate-sbom.php must run on the CLI.\n");
    exit(2);
}

$options = getopt('', ['root:', 'out:']);
$root = rtrim((string)($options['root'] ?? ''), '/');
$out = (string)($options['out'] ?? '');
if ($root === '' || $out === '' || !is_dir($root)) {
    fwrite(STDERR, "Usage: php tools/generate-sbom.php --root=<release dir> --out=<sbom.json>\n");
    exit(2);
}

$components = [];

$composerLock = $root . '/composer.lock';
if (is_file($composerLock)) {
    $lock = json_decode((string)file_get_contents($composerLock), true);
    foreach ((array)($lock['packages'] ?? []) as $package) {
        $name = (string)($package['name'] ?? '');
        $version = (string)($package['version'] ?? '');
        if ($name === '' || $version === '') {
            continue;
        }
        $components[] = [
            'type' => 'library',
            'bom-ref' => 'pkg:composer/' . $name . '@' . $version,
            'name' => $name,
            'version' => $version,
            'purl' => 'pkg:composer/' . $name . '@' . $version,
        ];
    }
}

$packageLock = $root . '/package-lock.json';
if (is_file($packageLock)) {
    $lock = json_decode((string)file_get_contents($packageLock), true);
    $packages = (array)($lock['packages'] ?? []);
    foreach ($packages as $path => $package) {
        // Skip the root project entry and dev-only dependencies; the archive
        // ships production bundles only.
        if ($path === '' || ($package['dev'] ?? false) === true) {
            continue;
        }
        // Lockfile v3 entries carry no name field; derive it from the path
        // (the segment after the last node_modules/, scope included).
        $marker = 'node_modules/';
        $pos = strrpos($path, $marker);
        $name = $pos === false ? '' : substr($path, $pos + strlen($marker));
        $version = (string)($package['version'] ?? '');
        if ($name === '' || $version === '') {
            continue;
        }
        $purlName = str_starts_with($name, '@')
            ? str_replace('/', '%2f', $name)
            : $name;
        $components[] = [
            'type' => 'library',
            'bom-ref' => 'pkg:npm/' . $purlName . '@' . $version,
            'name' => $name,
            'version' => $version,
            'purl' => 'pkg:npm/' . $purlName . '@' . $version,
        ];
    }
}

// Deterministic ordering keeps the artifact byte-reproducible; nested
// node_modules can repeat a name@version, so dedupe on bom-ref first.
$seen = [];
$components = array_values(array_filter($components, static function (array $c) use (&$seen): bool {
    return !isset($seen[$c['bom-ref']]) && ($seen[$c['bom-ref']] = true);
}));
usort($components, static fn(array $a, array $b): int => strcmp((string)$a['bom-ref'], (string)$b['bom-ref']));

$infoVersion = '';
$infoXml = $root . '/appinfo/info.xml';
if (is_file($infoXml)) {
    if (preg_match('/<version>([^<]+)<\/version>/', (string)file_get_contents($infoXml), $m)) {
        $infoVersion = $m[1];
    }
}

// Deterministic UUID (version-5 style) so identical inputs give identical SBOMs.
$uuidBytes = substr(hash('sha256', 'eva-ai-release-' . $infoVersion, true), 0, 16);
$uuidBytes[6] = chr((ord($uuidBytes[6]) & 0x0f) | 0x50);
$uuidBytes[8] = chr((ord($uuidBytes[8]) & 0x3f) | 0x80);
$uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($uuidBytes), 4));

$sbom = [
    'bomFormat' => 'CycloneDX',
    'specVersion' => '1.5',
    'serialNumber' => 'urn:uuid:' . $uuid,
    'version' => 1,
    'metadata' => [
        'component' => [
            'type' => 'application',
            'bom-ref' => 'pkg:generic/eva_ai@' . $infoVersion,
            'name' => 'eva_ai',
            'version' => $infoVersion !== '' ? $infoVersion : 'unknown',
        ],
        'tools' => [
            [
                'vendor' => 'EVA',
                'name' => 'generate-sbom.php',
            ],
        ],
    ],
    'components' => $components,
];

$json = json_encode($sbom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
if (file_put_contents($out, $json) === false) {
    fwrite(STDERR, "generate-sbom: cannot write {$out}\n");
    exit(1);
}
fwrite(STDOUT, 'generate-sbom: wrote ' . count($components) . " components to {$out}\n");
