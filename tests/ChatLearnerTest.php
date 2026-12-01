<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Service\ChatLearner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChatLearner::class)]
class ChatLearnerTest extends TestCase {
    public function testRegisteredLearningSettingStopsLearningBeforeReadingUserFiles(): void {
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            self::markTestSkipped('Nextcloud OCP interfaces are not available');
        }
        $config = $this->createMock(\OCA\EvaAi\Service\AppConfig::class);
        $config->expects(self::once())->method('setUserId')->with('alice');
        $config->expects(self::once())->method('get')->with('learning_enabled')->willReturn('0');
        $root = $this->createMock(\OCP\Files\IRootFolder::class);
        $root->expects(self::never())->method('getUserFolder');
        $learner = new ChatLearner($root, $config, $this->createMock(\Psr\Log\LoggerInterface::class));

        $learner->learnFromChat('alice', [
            ['role' => 'user', 'text' => 'I prefer local models for private projects.'],
        ]);
    }

    public function testExtractsGermanPersonalFacts(): void {
        $learner = (new \ReflectionClass(ChatLearner::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(ChatLearner::class, 'extractFacts');

        $facts = $method->invoke($learner, [
            ['role' => 'user', 'text' => 'Ich bevorzuge lokale Modelle für vertrauliche Projekte.'],
            ['role' => 'assistant', 'text' => 'Verstanden.'],
        ]);

        self::assertSame(['Ich bevorzuge lokale Modelle für vertrauliche Projekte.'], $facts);
    }

    public function testDoesNotLearnAssistantTextOrQuestions(): void {
        $learner = (new \ReflectionClass(ChatLearner::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(ChatLearner::class, 'extractFacts');

        $facts = $method->invoke($learner, [
            ['role' => 'assistant', 'text' => 'Ich bevorzuge sichere Konfigurationen.'],
            ['role' => 'user', 'text' => 'Ich möchte eine sichere Konfiguration?'],
        ]);

        self::assertSame([], $facts);
    }

    /**
     * Build a ChatLearner backed by a fake user home holding $knowledgeContent.
     * Returns [learner, writes] where writes collects every putContent payload.
     *
     * @return array{0:ChatLearner,1:\ArrayObject<int,string>}
     */
    private function learnerWithKnowledge(string $knowledgeContent): array {
        $writes = new \ArrayObject();
        $file = $this->createMock(\OCP\Files\File::class);
        $file->method('getContent')->willReturn($knowledgeContent);
        $file->method('putContent')->willReturnCallback(static function (string $data) use ($writes): int {
            $writes->append($data);
            return strlen($data);
        });
        $home = $this->createMock(\OCP\Files\IUserFolder::class);
        $home->method('nodeExists')->with('KNOWLEDGE.md')->willReturn(true);
        $home->method('get')->with('KNOWLEDGE.md')->willReturn($file);
        $root = $this->createMock(\OCP\Files\IRootFolder::class);
        $root->method('getUserFolder')->with('alice')->willReturn($home);
        $config = $this->createMock(\OCA\EvaAi\Service\AppConfig::class);
        $config->method('get')->willReturn('1');
        $learner = new ChatLearner($root, $config, $this->createMock(\Psr\Log\LoggerInterface::class));
        return [$learner, $writes];
    }

    public function testLearningAppendsIntoExistingCategorySection(): void {
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            self::markTestSkipped('Nextcloud OCP interfaces are not available');
        }
        $existing = "# Knowledge\n\n## My Preferences\n- 2026-01-01: I like tea.\n\n## My Projects\n- 2026-01-02: Apollo.\n";
        [$learner, $writes] = $this->learnerWithKnowledge($existing);

        $learner->learnFromChat('alice', [
            ['role' => 'user', 'text' => 'I prefer local models for private projects.'],
        ]);

        self::assertCount(1, $writes);
        $updated = (string)$writes[0];
        self::assertStringContainsString('- ' . date('Y-m-d') . ': I prefer local models for private projects.', $updated);
        // The fact lands inside the preferences section, before the next header.
        $prefPos = strpos($updated, '## My Preferences');
        $projPos = strpos($updated, '## My Projects');
        $factPos = strpos($updated, 'I prefer local models');
        self::assertTrue($prefPos < $factPos && $factPos < $projPos);
        // Existing content is retained.
        self::assertStringContainsString('I like tea.', $updated);
        self::assertStringContainsString('Apollo.', $updated);
    }

    public function testRepeatedLearningDoesNotDuplicateStoredFacts(): void {
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            self::markTestSkipped('Nextcloud OCP interfaces are not available');
        }
        $existing = "## My Preferences\n- 2026-01-01: I like tea.\n";
        [$learner, $writes] = $this->learnerWithKnowledge($existing);
        $messages = [
            ['role' => 'user', 'text' => 'I prefer local models for private projects.'],
        ];

        $learner->learnFromChat('alice', $messages);
        self::assertCount(1, $writes);
        $afterFirst = (string)$writes[0];

        // Simulate the next conversation seeing the file as the first write left it.
        [$learner2, $writes2] = $this->learnerWithKnowledge($afterFirst);
        $learner2->learnFromChat('alice', $messages);
        self::assertCount(0, $writes2, 'The same fact must not be appended twice.');
    }

    public function testManualUndatedBulletAlsoCountsAsKnownFact(): void {
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            self::markTestSkipped('Nextcloud OCP interfaces are not available');
        }
        $existing = "## My Preferences\n- I prefer local models for private projects.\n";
        [$learner, $writes] = $this->learnerWithKnowledge($existing);

        $learner->learnFromChat('alice', [
            ['role' => 'user', 'text' => 'I prefer local models for private projects.'],
        ]);

        self::assertCount(0, $writes);
    }
}
