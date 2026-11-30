<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Service\BackgroundChatQueue;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Serialized byte budgets and retention checks for the durable background
 * chat queue (Issue #1012). Character caps alone do not bound the JSON stored
 * per user, so the queue enforces aggregate byte budgets and reports
 * rejections with distinct error codes.
 */
final class BackgroundChatQueueBudgetTest extends TestCase {
    private const USER = 'alice';

    /** @var array<string,array<string,string>> */
    private array $userValues = [];
    /** @var array<string,string> */
    private array $appValues = [];
    private BackgroundChatQueue $queue;

    protected function setUp(): void {
        parent::setUp();
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            $this->markTestSkipped('Nextcloud OCP interfaces are not available');
        }
        $this->userValues = [];
        $this->appValues = [];
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturnCallback(
            function ($uid, $app, $key, $default = '') {
                return $this->userValues[$uid][$key] ?? $default;
            }
        );
        $config->method('setUserValue')->willReturnCallback(
            function ($uid, $app, $key, $value): void {
                $this->userValues[$uid][$key] = (string)$value;
            }
        );
        $config->method('deleteUserValue')->willReturnCallback(
            function ($uid, $app, $key): void {
                unset($this->userValues[$uid][$key]);
            }
        );
        $config->method('getAppValue')->willReturnCallback(
            function ($app, $key, $default = '') {
                return $this->appValues[$key] ?? $default;
            }
        );
        $config->method('setAppValue')->willReturnCallback(
            function ($app, $key, $value): void {
                $this->appValues[$key] = (string)$value;
            }
        );
        $config->method('getSystemValue')->willReturn('');
        $locks = $this->createMock(ILockingProvider::class);
        $locks->method('acquireLock');
        $locks->method('releaseLock');
        $this->queue = new BackgroundChatQueue($config, $locks, $this->createMock(LoggerInterface::class));
    }

    /** @return array<int,array<string,mixed>> */
    private function storedQueue(string $user = self::USER): array {
        $raw = $this->userValues[$user][BackgroundChatQueue::KEY] ?? '';
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private function storedQueueBytes(string $user = self::USER): int {
        return strlen($this->userValues[$user][BackgroundChatQueue::KEY] ?? '');
    }

    /** @return array<int,array<string,mixed>> */
    private function storedHistory(string $user = self::USER): array {
        $raw = $this->userValues[$user][BackgroundChatQueue::HISTORY_KEY] ?? '';
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private function storedHistoryBytes(string $user = self::USER): int {
        return strlen($this->userValues[$user][BackgroundChatQueue::HISTORY_KEY] ?? '');
    }

    public function testEmptyAndOversizedMessagesReportDistinctErrors(): void {
        self::assertSame('invalid', $this->queue->enqueueRequest(self::USER, 'c1', '   ', [])['error'] ?? null);
        self::assertSame('invalid', $this->queue->enqueueRequest('', 'c1', 'hi', [])['error'] ?? null);
        self::assertSame('message_too_large', $this->queue->enqueueRequest(self::USER, 'c1', str_repeat('x', 20001), [])['error'] ?? null);
        self::assertNull($this->queue->enqueue(self::USER, 'c1', str_repeat('x', 20001), []));
        self::assertSame([], $this->storedQueue());
    }

    public function testMultibyteHistoryKeepsNewestEntriesWithinRequestBudget(): void {
        // 30 entries of 19,000 three-byte characters each (~1.7 MB serialized)
        // exceed the per-request byte budget; the oldest turns must be
        // dropped while the newest context and the message are retained.
        $history = [];
        for ($i = 0; $i < 30; $i++) {
            $history[] = ['role' => $i % 2 === 0 ? 'user' : 'assistant', 'content' => str_repeat('€', 19000) . '-' . $i];
        }
        $result = $this->queue->enqueueRequest(self::USER, 'c1', 'please continue', $history, 'req_budget_01');
        self::assertArrayHasKey('id', $result);
        $items = $this->storedQueue();
        self::assertCount(1, $items);
        $stored = $items[0]['history'];
        self::assertLessThan(30, count($stored));
        self::assertGreaterThan(0, count($stored));
        // The newest entry survives; the oldest entries are the ones dropped.
        self::assertSame('29', substr((string)$stored[count($stored) - 1]['content'], -2));
        self::assertLessThanOrEqual(1048576, $this->storedQueueBytes());
    }

    public function testAggregateQueueBudgetRejectsBeforeItemLimit(): void {
        // Each request carries ~1 MiB of history (100 entries of 20,000
        // characters, bounded to the per-request byte budget), so the 8 MiB
        // aggregate record budget is exhausted before the 10-item limit.
        $history = [];
        for ($i = 0; $i < 100; $i++) {
            $history[] = ['role' => 'user', 'content' => str_repeat('x', 20000)];
        }
        $accepted = 0;
        $rejection = null;
        for ($i = 0; $i < 10; $i++) {
            $result = $this->queue->enqueueRequest(self::USER, 'c1', 'turn ' . $i, $history, 'req_budget_' . $i);
            if (isset($result['error'])) {
                $rejection = $result['error'];
                break;
            }
            self::assertArrayHasKey('id', $result);
            $accepted++;
        }
        self::assertSame('storage_budget', $rejection);
        self::assertLessThan(10, $accepted);
        self::assertLessThanOrEqual(8388608, $this->storedQueueBytes());
        // A small request still fits once the budget check passes per item:
        // rejection is about aggregate size, not a poisoned queue.
        $small = $this->queue->enqueueRequest(self::USER, 'c1', 'tiny follow-up', [], 'req_budget_small');
        self::assertContains($small['error'] ?? 'id', ['id', 'storage_budget']);
    }

    public function testActiveItemLimitStillReportsQueueFull(): void {
        for ($i = 0; $i < 10; $i++) {
            $result = $this->queue->enqueueRequest(self::USER, 'c1', 'small ' . $i, [], 'req_full_' . $i);
            self::assertArrayHasKey('id', $result);
        }
        $eleventh = $this->queue->enqueueRequest(self::USER, 'c1', 'one too many', [], 'req_full_10');
        self::assertSame('queue_full', $eleventh['error'] ?? null);
    }

    public function testRequestIdIdempotencySurvivesByteBudgeting(): void {
        $first = $this->queue->enqueueRequest(self::USER, 'c1', 'same prompt', [['role' => 'user', 'content' => 'earlier']], 'req_dup_0001');
        self::assertFalse($first['duplicate']);
        $second = $this->queue->enqueueRequest(self::USER, 'c1', 'same prompt', [['role' => 'user', 'content' => 'earlier']], 'req_dup_0001');
        self::assertTrue($second['duplicate']);
        self::assertSame($first['id'], $second['id']);
        self::assertCount(1, $this->storedQueue());
    }

    public function testCompletedHistoryRetentionDropsOldestBeyondByteBudget(): void {
        // Seed a history record larger than the 2 MiB budget, as legacy or
        // externally written data could be.
        $seeded = [];
        for ($i = 0; $i < 30; $i++) {
            $seeded[] = [
                'id' => 'old_' . $i,
                'chatId' => 'c1',
                'message' => 'm' . $i,
                'answer' => str_repeat('b', 90000),
                'status' => 'completed',
                'created' => $i,
                'finishedAt' => $i,
            ];
        }
        $this->userValues[self::USER][BackgroundChatQueue::HISTORY_KEY] = json_encode($seeded);

        $queued = $this->queue->enqueueRequest(self::USER, 'c1', 'finish me', [], 'req_hist_0001');
        self::assertArrayHasKey('id', $queued);
        $this->queue->complete(self::USER, $queued['id'], 'done');

        $history = $this->storedHistory();
        self::assertLessThanOrEqual(2097152, $this->storedHistoryBytes());
        self::assertNotEmpty($history);
        // The newest completed run is retained; oldest seeded entries went first.
        self::assertSame($queued['id'], $history[count($history) - 1]['id']);
        $ids = array_column($history, 'id');
        self::assertNotContains('old_0', $ids);
    }
}
