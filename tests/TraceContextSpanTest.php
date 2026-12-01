<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Service\TraceContext;
use OCP\Diagnostics\IEventLogger;
use PHPUnit\Framework\TestCase;

/**
 * Native diagnostics spans must stay bounded, fixed-name and content-free.
 * Requires the real OCP interfaces (NEXTCLOUD_ROOT); skipped otherwise.
 */
final class TraceContextSpanTest extends TestCase {
    private array $events = [];

    protected function setUp(): void {
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            self::markTestSkipped('OCP interfaces unavailable (set NEXTCLOUD_ROOT).');
        }
        $this->events = [];
    }

    private function context(): TraceContext {
        $logger = $this->createMock(IEventLogger::class);
        $logger->method('start')->willReturnCallback(function (string $id, string $description): void {
            $this->events[] = ['start', $id, $description];
        });
        $logger->method('end')->willReturnCallback(function (string $id): void {
            $this->events[] = ['end', $id];
        });
        return new TraceContext($logger);
    }

    /** @return list<string> span descriptions that were started, in order */
    private function startedDescriptions(): array {
        return array_values(array_map(
            static fn (array $e): string => $e[2],
            array_filter($this->events, static fn (array $e): bool => $e[0] === 'start'),
        ));
    }

    public function testProviderSpanWrapsOperationAndRestoresParent(): void {
        $context = $this->context();
        $context->run(function () use ($context): void {
            $parentSpan = $context->spanId();
            $seen = null;
            $context->span('provider.chat', function () use ($context, &$seen): void {
                $seen = $context->spanId();
                self::assertNotSame($context->spanId(), null);
            });
            self::assertNotNull($seen);
            self::assertNotSame($seen, $parentSpan);
            self::assertSame($parentSpan, $context->spanId());
        });

        $descriptions = $this->startedDescriptions();
        self::assertContains('EVA chat.request', $descriptions);
        self::assertContains('EVA provider.chat', $descriptions);
        // Every started span is closed exactly once.
        $started = array_filter($this->events, static fn (array $e): bool => $e[0] === 'start');
        $ended = array_filter($this->events, static fn (array $e): bool => $e[0] === 'end');
        self::assertCount(count($ended), $started);
        // Event IDs carry only trace/span identifiers — never content.
        foreach ($this->events as $event) {
            self::assertMatchesRegularExpression('/^eva_ai:[a-f0-9]{32}:[a-f0-9]{16}:(?:[a-f0-9]{16}|root)$/', $event[1]);
        }
    }

    public function testToolAndStoreSpanNamesAreAllowlisted(): void {
        $context = $this->context();
        $context->run(function () use ($context): void {
            foreach (['tool.execute', 'chat.store', 'usage.write', 'provider.followups'] as $name) {
                $context->span($name, static fn () => 'ok');
            }
            // Unknown names must pass through without emitting events.
            $before = count($this->events);
            $context->span('tool.execute.evil', static fn () => 'ok');
            self::assertCount($before, $this->events);
            // Root span names are reserved for run()/runGenerator().
            $context->span('chat.request', static fn () => 'ok');
            $context->span('chat.stream', static fn () => 'ok');
            self::assertCount($before, $this->events);
        });

        $descriptions = $this->startedDescriptions();
        self::assertContains('EVA tool.execute', $descriptions);
        self::assertContains('EVA chat.store', $descriptions);
        self::assertContains('EVA usage.write', $descriptions);
        self::assertContains('EVA provider.followups', $descriptions);
        self::assertSame(1, substr_count(implode('|', $descriptions), 'EVA chat.request'));
    }

    public function testSpanWithoutActiveTraceIsInert(): void {
        $context = $this->context();
        self::assertSame('ok', $context->span('provider.chat', static fn () => 'ok'));
        self::assertSame([], $this->events);
    }

    public function testSpanClosesOnException(): void {
        $context = $this->context();
        try {
            $context->run(function () use ($context): void {
                $context->span('tool.execute', function (): void {
                    throw new \RuntimeException('boom');
                });
            });
            self::fail('exception expected');
        } catch (\RuntimeException) {
        }
        $started = array_filter($this->events, static fn (array $e): bool => $e[0] === 'start');
        $ended = array_filter($this->events, static fn (array $e): bool => $e[0] === 'end');
        self::assertCount(count($ended), $started);
        // trace/span ids are restored after the failed run().
        self::assertNull($context->id());
        self::assertNull($context->spanId());
    }

    public function testSpanGeneratorStaysOpenAcrossIteration(): void {
        $context = $this->context();
        $result = [];
        $context->run(function () use ($context, &$result): void {
            $gen = $context->spanGenerator('provider.chat', function (): \Generator {
                yield 'a';
                yield 'b';
            });
            // Lazy: the span must not start before the generator is consumed.
            $countBefore = count($this->events);
            foreach ($gen as $value) {
                $result[] = $value;
            }
            self::assertGreaterThan($countBefore, count($this->events));
        });
        self::assertSame(['a', 'b'], $result);
        $descriptions = $this->startedDescriptions();
        self::assertContains('EVA provider.chat', $descriptions);
        $started = array_filter($this->events, static fn (array $e): bool => $e[0] === 'start');
        $ended = array_filter($this->events, static fn (array $e): bool => $e[0] === 'end');
        self::assertCount(count($ended), $started);
    }

    public function testSpanGeneratorClosesOnExceptionAndRestoresSpanId(): void {
        $context = $this->context();
        try {
            $context->run(function () use ($context): void {
                $parent = $context->spanId();
                $gen = $context->spanGenerator('provider.chat', function (): \Generator {
                    yield 'x';
                    throw new \RuntimeException('stream failed');
                });
                foreach ($gen as $_) {
                }
            });
            self::fail('exception expected');
        } catch (\RuntimeException) {
        }
        $started = array_filter($this->events, static fn (array $e): bool => $e[0] === 'start');
        $ended = array_filter($this->events, static fn (array $e): bool => $e[0] === 'end');
        self::assertCount(count($ended), $started);
        self::assertNull($context->id());
    }

    public function testChildSpanPropagatesNewSpanIdDownstream(): void {
        $context = $this->context();
        $context->run(function () use ($context): void {
            $rootHeaders = $context->outboundHeaders();
            $context->span('retrieval', function () use ($context, $rootHeaders): void {
                $childHeaders = $context->outboundHeaders();
                self::assertNotSame($rootHeaders, $childHeaders);
                // Same trace id, new span id in the traceparent.
                self::assertStringStartsWith('00-' . $context->id() . '-', $childHeaders['traceparent']);
                self::assertStringEndsWith('-00', $childHeaders['traceparent']);
            });
            self::assertSame($rootHeaders, $context->outboundHeaders());
        });
    }
}
