<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Service\AppConfig;
use OCA\EvaAi\Service\EmbeddingCache;
use OCA\EvaAi\Service\Ollama;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EmbeddingCacheTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            $this->markTestSkipped('Nextcloud OCP interfaces are not available');
        }
    }

    public function testCacheIsUserIsolatedAndStoresValidatedMetadata(): void {
        $values = [];
        $cache = new class($values) implements \OCP\ICache {
            public function __construct(private array &$values) {
            }
            public function get(string $key): mixed {
                return $this->values[$key]['value'] ?? null;
            }
            public function set(string $key, mixed $value, int $ttl = 0): bool {
                $this->values[$key] = ['ttl' => $ttl, 'value' => $value];
                return true;
            }
            public function hasKey(string $key): bool {
                return isset($this->values[$key]);
            }
            public function remove(string $key): bool {
                unset($this->values[$key]);
                return true;
            }
            public function clear(string $prefix = ''): bool {
                foreach (array_keys($this->values) as $key) {
                    if ($prefix === '' || str_starts_with($key, $prefix)) {
                        unset($this->values[$key]);
                    }
                }
                return true;
            }
            public static function isAvailable(): bool {
                return true;
            }
        };
        $cacheFactory = $this->createMock(\OCP\ICacheFactory::class);
        $cacheFactory->expects(self::once())->method('createDistributed')->with('eva_ai_embedding_')->willReturn($cache);
        $config = $this->createMock(AppConfig::class);
        $config->method('get')->with('embedding_model')->willReturn('nomic-embed-text');
        $config->method('ollamaUrl')->willReturn('http://127.0.0.1:11434');

        $store = new EmbeddingCache($cacheFactory, $config, $this->createMock(LoggerInterface::class));
        $store->putMany([['userId' => 'alice', 'text' => "hello\nworld", 'vector' => [1, 2.5]]]);

        self::assertCount(2, $values);
        $ttlValues = array_map(static fn(array $entry): int => $entry['ttl'], $values);
        self::assertSame([2592000, 2592000], array_values($ttlValues));
        self::assertSame(['vector' => [1.0, 2.5], 'dimension' => 2], $store->get('alice', 'hello world'));
        self::assertNull($store->get('bob', 'hello world'));

        $values[array_key_first($values)]['value']['model'] = 'changed-model';
        self::assertNull($store->get('alice', 'hello world'));
    }

    public function testOllamaBatchReusesCacheAndCoalescesDuplicateMisses(): void {
        $config = $this->createMock(AppConfig::class);
        $config->method('get')->willReturnCallback(static fn(string $key): string => $key === 'embedding_model' ? 'nomic-embed-text' : '');
        $config->method('ollamaUrl')->willReturn('http://127.0.0.1:11434');

        $cache = $this->createMock(EmbeddingCache::class);
        $cache->expects(self::exactly(3))->method('get')->willReturnCallback(
            static fn(string $userId, string $text): ?array => $text === 'cached'
                ? ['vector' => [9.0, 9.0], 'dimension' => 2]
                : null
        );
        $cache->expects(self::once())->method('putMany')->with(self::callback(static function (array $entries): bool {
            return count($entries) === 1
                && $entries[0]['userId'] === 'alice'
                && $entries[0]['text'] === 'new';
        }));

        $response = $this->createMock(\OCP\Http\Client\IResponse::class);
        $response->method('getBody')->willReturn(json_encode(['embeddings' => [[1, 2]]], JSON_THROW_ON_ERROR));
        $client = $this->createMock(\OCP\Http\Client\IClient::class);
        $client->expects(self::once())->method('post')->with(
            'http://127.0.0.1:11434/api/embed',
            self::callback(static fn(array $options): bool => ($options['json']['input'] ?? []) === ['new'])
        )->willReturn($response);
        $clientService = $this->createMock(\OCP\Http\Client\IClientService::class);
        $clientService->expects(self::once())->method('newClient')->willReturn($client);
        $cacheFactory = $this->createMock(\OCP\ICacheFactory::class);
        $ollama = new Ollama(
            $config,
            $clientService,
            $this->createMock(LoggerInterface::class),
            $cacheFactory,
            $cache
        );

        [$vectors, $error] = $ollama->embedBatch(['cached', 'new', 'new'], 'alice');
        self::assertNull($error);
        self::assertSame([[9.0, 9.0], [1.0, 2.0], [1.0, 2.0]], $vectors);
        self::assertSame(['cache_hits' => 1, 'cache_misses' => 1, 'ollama_requests' => 1], $ollama->lastEmbeddingStats());
    }

    /**
     * Issue #993: a dead distributed cache must degrade to "no cache", never
     * to failed embeddings. Every public entry point stays non-throwing and
     * the factory is not hammered while the cooldown is active.
     */
    public function testCacheBackendOutageIsNonFatalAndEntersCooldown(): void {
        $cacheFactory = $this->createMock(\OCP\ICacheFactory::class);
        $cacheFactory->expects(self::once())
            ->method('createDistributed')
            ->willThrowException(new \RuntimeException('redis connection refused'));
        $config = $this->createMock(AppConfig::class);
        $config->method('get')->willReturn('nomic-embed-text');
        $config->method('ollamaUrl')->willReturn('http://127.0.0.1:11434');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('debug');

        $store = new EmbeddingCache($cacheFactory, $config, $logger);

        self::assertFalse($store->available());
        self::assertNull($store->get('alice', 'some text'));
        $store->putMany([['userId' => 'alice', 'text' => 't', 'vector' => [1.0]]]);
        $store->clear();
        $store->clearUser('alice');

        // While the cooldown holds, further calls must not retry the factory.
        self::assertFalse($store->available());
        self::assertNull($store->get('alice', 'some text'));
    }

    /** A failing ICache (backend dies after creation) behaves the same way. */
    public function testFailingCacheInstanceIsTreatedAsUnavailable(): void {
        $cache = new class implements \OCP\ICache {
            public function get(string $key): mixed { throw new \RuntimeException('backend gone'); }
            public function set(string $key, mixed $value, int $ttl = 0): bool { throw new \RuntimeException('backend gone'); }
            public function hasKey(string $key): bool { throw new \RuntimeException('backend gone'); }
            public function remove(string $key): bool { throw new \RuntimeException('backend gone'); }
            public function clear(string $prefix = ''): bool { throw new \RuntimeException('backend gone'); }
            public static function isAvailable(): bool { return true; }
        };
        $cacheFactory = $this->createMock(\OCP\ICacheFactory::class);
        $cacheFactory->method('createDistributed')->willReturn($cache);
        $config = $this->createMock(AppConfig::class);
        $config->method('get')->willReturn('nomic-embed-text');
        $config->method('ollamaUrl')->willReturn('http://127.0.0.1:11434');

        $store = new EmbeddingCache($cacheFactory, $config, $this->createMock(LoggerInterface::class));

        self::assertTrue($store->available());
        self::assertNull($store->get('alice', 'text'));
        $store->putMany([['userId' => 'alice', 'text' => 't', 'vector' => [1.0]]]);
        // The first failing call already tripped the cooldown.
        self::assertFalse($store->available());
    }

    /** After the cooldown the same instance recovers once the backend is back. */
    public function testCacheRecoversAfterCooldown(): void {
        $values = [];
        $healthy = new class($values) implements \OCP\ICache {
            public function __construct(private array &$values) {
            }
            public function get(string $key): mixed {
                return $this->values[$key]['value'] ?? null;
            }
            public function set(string $key, mixed $value, int $ttl = 0): bool {
                $this->values[$key] = ['ttl' => $ttl, 'value' => $value];
                return true;
            }
            public function hasKey(string $key): bool {
                return isset($this->values[$key]);
            }
            public function remove(string $key): bool {
                unset($this->values[$key]);
                return true;
            }
            public function clear(string $prefix = ''): bool {
                foreach (array_keys($this->values) as $key) {
                    if ($prefix === '' || str_starts_with($key, $prefix)) {
                        unset($this->values[$key]);
                    }
                }
                return true;
            }
            public static function isAvailable(): bool {
                return true;
            }
        };
        $calls = 0;
        $cacheFactory = $this->createMock(\OCP\ICacheFactory::class);
        $cacheFactory->method('createDistributed')->willReturnCallback(
            static function () use (&$calls, $healthy): \OCP\ICache {
                $calls++;
                // First attempt simulates the outage, later ones the recovery.
                if ($calls === 1) {
                    throw new \RuntimeException('redis connection refused');
                }
                return $healthy;
            }
        );
        $config = $this->createMock(AppConfig::class);
        $config->method('get')->willReturn('nomic-embed-text');
        $config->method('ollamaUrl')->willReturn('http://127.0.0.1:11434');

        $store = new EmbeddingCache($cacheFactory, $config, $this->createMock(LoggerInterface::class));
        self::assertNull($store->get('alice', 'text'));

        // Simulate the cooldown elapsing (15 s in production) without waiting.
        $prop = new \ReflectionProperty(EmbeddingCache::class, 'unavailableUntil');
        $prop->setAccessible(true);
        $prop->setValue($store, 0);

        $store->putMany([['userId' => 'alice', 'text' => 'recovered', 'vector' => [1.0, 2.0]]]);
        self::assertSame(['vector' => [1.0, 2.0], 'dimension' => 2], $store->get('alice', 'recovered'));
        self::assertGreaterThanOrEqual(2, $calls);
    }
}
