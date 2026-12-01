<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Service\AppConfig;
use OCA\EvaAi\Service\ModelSelectionValidator;
use OCA\EvaAi\Service\Ollama;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for Issue #988: an endpoint-only settings update must
 * re-validate the retained model selections against the new server's
 * advertised capabilities instead of skipping them.
 */
#[CoversClass(ModelSelectionValidator::class)]
final class ModelSelectionValidatorTest extends TestCase {
    private function validator(array $stored, array $capabilities, ?string &$calledUrl = null): ModelSelectionValidator {
        $config = $this->createMock(AppConfig::class);
        $config->method('get')->willReturnCallback(
            static fn(string $key): string => (string)($stored[$key] ?? '')
        );
        $ollama = $this->createMock(Ollama::class);
        $ollama->method('capabilities')->willReturnCallback(
            static function (?string $url) use ($capabilities, &$calledUrl): array {
                $calledUrl = $url;
                return $capabilities;
            }
        );
        return new ModelSelectionValidator($config, $ollama);
    }

    private function capabilities(array $models): array {
        return ['available' => true, 'online' => true, 'error' => null, 'models' => $models];
    }

    public function testEndpointOnlyChangeRevalidatesRetainedChatModel(): void {
        $stored = [
            'chat_provider' => 'ollama',
            'chat_model' => 'embed-only-model',
            'embedding_model' => 'nomic-embed-text',
            'summary_model' => '',
        ];
        $caps = $this->capabilities([
            'embed-only-model' => ['roles' => ['embedding'], 'declared' => ['embedding'], 'heuristic' => false],
            'nomic-embed-text' => ['roles' => ['embedding'], 'declared' => ['embedding'], 'heuristic' => false],
        ]);
        $calledUrl = null;
        $validator = $this->validator($stored, $caps, $calledUrl);

        $errors = $validator->validate(['ollama_url' => 'http://other-host:11434']);

        self::assertSame('http://other-host:11434', $calledUrl);
        self::assertCount(1, $errors);
        self::assertStringContainsString('chat_model', $errors[0]);
        self::assertStringContainsString('embed-only-model', $errors[0]);
    }

    public function testEndpointOnlyChangeAcceptsCompatibleRetainedModels(): void {
        $stored = [
            'chat_provider' => 'ollama',
            'chat_model' => 'llama3.1',
            'embedding_model' => 'nomic-embed-text',
            'summary_model' => '',
        ];
        $caps = $this->capabilities([
            'llama3.1' => ['roles' => ['chat'], 'declared' => ['completion'], 'heuristic' => false],
            'nomic-embed-text' => ['roles' => ['embedding'], 'declared' => ['embedding'], 'heuristic' => false],
        ]);
        $validator = $this->validator($stored, $caps);

        self::assertSame([], $validator->validate(['ollama_url' => 'http://other-host:11434']));
    }

    public function testPendingModelSelectionStillValidated(): void {
        $stored = [
            'chat_provider' => 'ollama',
            'chat_model' => 'llama3.1',
            'embedding_model' => '',
            'summary_model' => '',
        ];
        $caps = $this->capabilities([
            'llama3.1' => ['roles' => ['chat'], 'declared' => ['completion'], 'heuristic' => false],
            'nomic-embed-text' => ['roles' => ['embedding'], 'declared' => ['embedding'], 'heuristic' => false],
        ]);
        $validator = $this->validator($stored, $caps);

        $errors = $validator->validate(['embedding_model' => 'llama3.1']);

        self::assertCount(1, $errors);
        self::assertStringContainsString('embedding_model', $errors[0]);
    }

    public function testUnavailableEndpointStillSkipsValidation(): void {
        $validator = $this->validator(
            ['chat_provider' => 'ollama', 'chat_model' => 'whatever'],
            ['available' => false, 'online' => false, 'error' => 'offline', 'models' => []]
        );

        self::assertSame([], $validator->validate(['ollama_url' => 'http://other-host:11434']));
    }

    public function testUnrelatedPendingKeysDoNotTriggerValidation(): void {
        $config = $this->createMock(AppConfig::class);
        $config->expects(self::never())->method('get');
        $ollama = $this->createMock(Ollama::class);
        $ollama->expects(self::never())->method('capabilities');
        $validator = new ModelSelectionValidator($config, $ollama);

        self::assertSame([], $validator->validate(['chunk_size' => 512]));
    }
}
