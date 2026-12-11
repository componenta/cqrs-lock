<?php

declare(strict_types=1);

use Componenta\Backoff\FixedBackoff;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
use Componenta\Clock\SleeperInterface;
use Componenta\Retry\RetryExecutor;
use Componenta\CQRS\Command\Exception\RetryableExceptionInterface;
use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\PipelineHandler;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\CQRS\Command\Middleware\RetryMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Componenta\CQRS\Lock\Attribute\Lock;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\CQRS\Tests\Support\RecordingLeaseManager;
use Componenta\Lock\MemoryLockManager;

$package = dirname(__DIR__);
$loader = require $package . '/vendor/autoload.php';
$retrySource = $argv[1] ?? dirname($package) . '/cqrs-retry/src';
if (!is_file($retrySource . '/Retry/Attribute/Retry.php')) {
    throw new RuntimeException('Pass the current cqrs-retry source directory as the first argument.');
}
$loader->addPsr4('Componenta\\CQRS\\', $retrySource, true);
$loader->addPsr4('Componenta\\CQRS\\', $package . '/src', true);

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

#[Lock(static function (TopologyCommand $command): string {
    ++$command->keyCalls;

    return 'topology-resource';
}, ttlMilliseconds: 100, waitMilliseconds: 0)]
#[Retry(maxAttempts: 3, backoff: new FixedBackoff(4), maxElapsedMilliseconds: 20, when: static function (Throwable $failure, OperationInterface $operation, int $failedAttempt): bool {
    $operation->command->decisions[] = $failedAttempt;

    return $failure instanceof RuntimeException;
})]
final class TopologyCommand
{
    public int $keyCalls = 0;
    public array $decisions = [];
}

#[Lock(static function (DefaultTopologyCommand $command): string {
    ++$command->keyCalls;

    return 'topology-resource';
}, ttlMilliseconds: 1000, waitMilliseconds: 0)]
#[Retry]
final class DefaultTopologyCommand
{
    public int $keyCalls = 0;
}

final class TopologyTransientException extends RuntimeException implements RetryableExceptionInterface {}

$results = [];
foreach ([false, true] as $default) {
    foreach ([
        ['lock-then-retry', false],
        ['retry-then-lock', false],
        ['lock-then-retry', true],
        ['retry-then-lock', true],
    ] as [$order, $interrupt]) {
        $clock = new ManualMonotonicClock();
        $store = new RecordingLeaseManager($clock);
        $factory = $store->manager;
        $metadata = new ReflectionCommandMetadataProvider();
        $lock = new ResourceLockMiddleware($store, $metadata);
        $sleeper = new class ($clock, $factory, $order === 'lock-then-retry', $interrupt) implements SleeperInterface {
            public array $waits = [];
            private ManualSleeper $native;

            public function __construct(ManualMonotonicClock $clock, private MemoryLockManager $manager, private bool $expectHeld, private bool $interrupt)
            {
                $this->native = new ManualSleeper($clock);
            }

            public function sleepMicroseconds(int $microseconds): void
            {
                $this->waits[] = $microseconds;
                $probe = $this->manager->tryAcquireLease('topology-resource', 1);
                verify(($probe === null) === $this->expectHeld, 'Resource ownership during retry wait must follow middleware order.');
                if ($probe !== null) {
                    verify($probe->release(), 'Wait probe must release its own ownership.');
                }
                // The first wait of each interval may complete only 1.5 ms.
                // All configured and default intervals exceed this amount.
                $this->native->sleepMicroseconds($this->interrupt && count($this->waits) % 2 === 1 ? 1_500 : $microseconds);
            }
        };
        $retry = new RetryMiddleware($metadata, executor: new RetryExecutor($sleeper, $clock));

        // Reuse the same middleware, clock and real lease manager for two
        // distinct default operations. No policy-cache internals are inspected.
        for ($dispatch = 1; $dispatch <= ($default ? 2 : 1); ++$dispatch) {
            $sleeper->waits = [];
            $origin = $clock->nowNanoseconds();
            $savedBefore = count($store->saved);
            $deletedBefore = count($store->deleted);
            $command = $default ? new DefaultTopologyCommand() : new TopologyCommand();
            $operation = Operation::create($command);
            $success = $operation->withResult(new OperationResult('done'));
            $handler = new class ($factory, $operation, $success, $clock, $default) implements OperationHandlerInterface {
                public int $attempts = 0;
                public array $starts = [];

                public function __construct(
                    private MemoryLockManager $factory,
                    private OperationInterface $original,
                    private OperationInterface $success,
                    private ManualMonotonicClock $clock,
                    private bool $default,
                ) {}

                public function handle(OperationInterface $operation): OperationInterface
                {
                    verify($operation === $this->original, 'Every attempt must receive the current original operation.');
                    verify($this->factory->tryAcquireLease('topology-resource', 1000) === null, 'The real resource must stay locked during each handler attempt.');
                    $this->starts[] = $this->clock->nowNanoseconds();
                    $this->clock->advance(2_000_000);
                    if (++$this->attempts < 3) {
                        throw $this->default
                            ? new TopologyTransientException('transient')
                            : new RuntimeException('transient');
                    }

                    return $this->success;
                }
            };
            $pipeline = PipelineHandler::compile($handler, $order === 'lock-then-retry' ? [$lock, $retry] : [$retry, $lock]);
            verify($pipeline->handle($operation) === $success, 'The exact successful handler result must be returned.');
            $expectedAcquisitions = $order === 'lock-then-retry' ? 1 : 3;
            verify($handler->attempts === 3, 'There must be three downstream attempts.');
            verify(count($sleeper->waits) === ($interrupt ? 4 : 2), 'Both retry intervals must be completed.');
            $firstDelay = $sleeper->waits[0];
            $secondDelay = $sleeper->waits[$interrupt ? 2 : 1];
            if ($default) {
                foreach ([$firstDelay, $secondDelay] as $delay) {
                    verify($delay >= 75_000 && $delay <= 125_000 && $delay % 1000 === 0, 'Default backoff must stay within its documented integer-millisecond bounds.');
                }
            } else {
                verify($firstDelay === 4_000 && $secondDelay === 4_000, 'The explicit policy must use its exact delay.');
            }
            $expectedWaits = $interrupt
                ? [$firstDelay, $firstDelay - 1_500, $secondDelay, $secondDelay - 1_500]
                : [$firstDelay, $secondDelay];
            verify($sleeper->waits === $expectedWaits, 'The complete delay must survive early sleeper returns.');
            $expectedStarts = [0, 2_000_000 + $firstDelay * 1000, 4_000_000 + ($firstDelay + $secondDelay) * 1000];
            $starts = array_map(static fn (int $tick): int => $tick - $origin, $handler->starts);
            $elapsed = $clock->nowNanoseconds() - $origin;
            verify($starts === $expectedStarts, 'Every retry must respect work time and the full delay.');
            verify($elapsed === 6_000_000 + ($firstDelay + $secondDelay) * 1000, 'The pipeline must account for all work and waits.');
            $decisions = $command instanceof TopologyCommand ? $command->decisions : [];
            if (!$default) {
                verify($decisions === [1, 2], 'Only failures with another attempt may be classified.');
            }
            verify($command->keyCalls === $expectedAcquisitions, 'The key must be resolved once per lock middleware entry.');
            $acquisitions = count($store->saved) - $savedBefore;
            $releases = count($store->deleted) - $deletedBefore;
            verify($acquisitions === $expectedAcquisitions, 'Acquisition count must follow pipeline order.');
            verify($releases === $expectedAcquisitions, 'Every acquisition must be released.');
            $name = ($default ? 'default-' : '') . $order . ($interrupt ? '-interrupted' : '') . ($default ? '-dispatch-' . $dispatch : '');
            $results[$name] = [
                'attempts' => $handler->attempts,
                'keyCalls' => $command->keyCalls,
                'acquisitions' => $acquisitions,
                'releases' => $releases,
                'decisions' => $decisions,
                'waitMicroseconds' => $sleeper->waits,
                'attemptStartNanoseconds' => $starts,
                'elapsedMilliseconds' => intdiv($elapsed, 1_000_000),
            ];
            $contender = $factory->tryAcquireLease('topology-resource', 1000);
            verify($contender !== null, 'The resource must be available after the whole pipeline.');
            verify($contender->release(), 'The post-dispatch probe must release its ownership.');
        }
    }
}

echo json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
