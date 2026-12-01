<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Offline regression coverage for the opt-in provider smoke runner
 * (tools/provider-smoke.php, issue #990). The live cases only run when an
 * operator invokes the script with real credentials; CI exercises the
 * self-test fixtures and the usage guards so the harness itself stays
 * honest without any network access.
 */
final class ProviderSmokeTest extends TestCase {
    private function script(): string {
        return dirname(__DIR__) . '/tools/provider-smoke.php';
    }

    private function runScript(array $args): array {
        $command = 'php ' . escapeshellarg($this->script()) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        $output = [];
        $code = 1;
        exec($command, $output, $code);
        return [$code, implode("\n", $output)];
    }

    public function testSelfTestFixturesPassWithoutNetwork(): void {
        [$code, $output] = $this->runScript(['--self-test']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('all checks passed', $output);
    }

    public function testMissingKeyEnvRefusesToRun(): void {
        [$code, $output] = $this->runScript(['--provider=groq', '--model=openai/gpt-oss-20b', '--cases=chat']);
        self::assertSame(2, $code);
        self::assertStringContainsString('EVA_SMOKE_GROQ_KEY', $output);
    }

    public function testUnknownProviderIsRejected(): void {
        [$code] = $this->runScript(['--provider=not-a-provider']);
        self::assertSame(2, $code);
    }
}
