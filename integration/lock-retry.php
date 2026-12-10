<?php

declare(strict_types=1);

use Componenta\Backoff\FixedBackoff;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
use Componenta\Clock\SleeperInterface;
use Componenta\Retry\RetryExecutor;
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

$results = [];
foreach ([
    ['lock-then-retry', false],
    ['retry-then-lock', false],
    ['lock-then-retry', true],
    ['retry-then-lock', true],
] as [$order, $interrupt]) {
    $clock = new ManualMonotonicClock();
    $store = new RecordingLeaseManager($clock->nowNanoseconds(...));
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
            // An interruptible sleeper can return before the requested interval.
            // Every 4 ms delay is split into an actual 1.5 ms wait and a 2.5 ms wait.
            $this->native->sleepMicroseconds($this->interrupt && count($this->waits) % 2 === 1 ? 1_500 : $microseconds);
        }
    };
    $retry = new RetryMiddleware($metadata, executor: new RetryExecutor($sleeper, $clock));
    $command = new TopologyCommand();
    $operation = Operation::create($command);
    $success = $operation->withResult(new OperationResult('done'));
    $handler = new class ($factory, $operation, $success, $clock) implements OperationHandlerInterface {
        public int $attempts = 0;
        public array $starts = [];

        public function __construct(
            private MemoryLockManager $factory,
            private OperationInterface $original,
            private OperationInterface $success,
            private ManualMonotonicClock $clock,
        ) {}

        public function handle(OperationInterface $operation): OperationInterface
        {
            verify($operation === $this->original, 'Every attempt must receive the original operation.');
            $contender = $this->factory->tryAcquireLease('topology-resource', 1000);
            verify($contender === null, 'The real resource must stay locked during each handler attempt.');
            $this->starts[] = $this->clock->nowNanoseconds();
            $this->clock->advance(2_000_000);
            if (++$this->attempts < 3) {
                throw new RuntimeException('transient');
            }

            return $this->success;
        }
    };
    $pipeline = PipelineHandler::compile($handler, $order === 'lock-then-retry' ? [$lock, $retry] : [$retry, $lock]);
    verify($pipeline->handle($operation) === $success, 'The exact successful handler result must be returned.');
    $expectedAcquisitions = $order === 'lock-then-retry' ? 1 : 3;
    verify($handler->attempts === 3, 'There must be three downstream attempts.');
    verify($handler->starts === [0, 6_000_000, 12_000_000], 'Every retry must respect work time and the full delay.');
    verify($sleeper->waits === ($interrupt ? [4_000, 2_500, 4_000, 2_500] : [4_000, 4_000]), 'The complete delay must survive early sleeper returns.');
    verify($clock->nowNanoseconds() === 14_000_000, 'The pipeline must account for all work and waits.');
    verify($command->decisions === [1, 2], 'Only failures with another attempt may be classified.');
    verify($command->keyCalls === $expectedAcquisitions, 'The key must be resolved once per lock middleware entry.');
    verify(count($store->saved) === $expectedAcquisitions, 'Acquisition count must follow pipeline order.');
    verify(count($store->deleted) === $expectedAcquisitions, 'Every acquisition must be released.');
    $results[$order . ($interrupt ? '-interrupted' : '')] = [
        'attempts' => $handler->attempts,
        'keyCalls' => $command->keyCalls,
        'acquisitions' => count($store->saved),
        'releases' => count($store->deleted),
        'decisions' => $command->decisions,
        'waitMicroseconds' => $sleeper->waits,
        'attemptStartNanoseconds' => $handler->starts,
        'elapsedMilliseconds' => intdiv($clock->nowNanoseconds(), 1_000_000),
    ];
    $contender = $factory->tryAcquireLease('topology-resource', 1000);
    verify($contender !== null, 'The resource must be available after the whole pipeline.');
    $contender->release();
}

echo json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
