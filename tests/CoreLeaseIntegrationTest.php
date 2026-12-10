<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Lock\Attribute\Lock;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
use Componenta\Lock\MemoryLockManager;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\LockException;
use Componenta\CQRS\Command\Exception\LockAcquisitionException;
use Componenta\CQRS\Command\Exception\LockReleaseException;

#[Lock('unification:resource')]
final class UnifiedLockCommand {}

it('holds the exclusive core lease throughout command handling and releases the same ownership', function (): void {
    $manager = new MemoryLockManager(new ManualMonotonicClock());
    $middleware = new ResourceLockMiddleware($manager, new ReflectionCommandMetadataProvider());
    $operation = Operation::create(new UnifiedLockCommand());
    $handler = new class ($manager) implements OperationHandlerInterface {
        public function __construct(private MemoryLockManager $manager) {}

        public function handle(OperationInterface $operation): OperationInterface
        {
            expect($this->manager->tryAcquireLease('unification:resource', 1000))->toBeNull();
            return $operation;
        }
    };

    expect($middleware->execute($operation, $handler))->toBe($operation);
    $successor = $manager->tryAcquireLease('unification:resource', 1000);
    expect($successor)->not->toBeNull();
    expect($successor->release())->toBeTrue();
});


#[Lock('unification:wait', ttlMilliseconds: 50, waitMilliseconds: 30)]
final class WaitingLeaseCommand {}

#[Lock('unification:expiry', ttlMilliseconds: 10, waitMilliseconds: 0)]
final class ExpiringLeaseCommand {}

it('waits only within the configured budget and starts the lease at acquisition', function (): void {
    $clock = new ManualMonotonicClock();
    $sleep = new ManualSleeper($clock);
    $manager = new MemoryLockManager($clock);
    $previous = $manager->tryAcquireLease('unification:wait', 15);
    expect($previous)->not->toBeNull();
    $waiter = new LockWaiter(10, $clock, $sleep);
    $middleware = new ResourceLockMiddleware($manager, new ReflectionCommandMetadataProvider(), $waiter);
    $operation = Operation::create(new WaitingLeaseCommand());
    $handler = new class ($manager, $clock) implements OperationHandlerInterface {
        public function __construct(private MemoryLockManager $manager, private ManualMonotonicClock $clock) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            expect($this->clock->nowNanoseconds())->toBe(20_000_000);
            expect($this->manager->tryAcquireLease('unification:wait', 1))->toBeNull();
            $this->clock->advance(49_999_999);
            expect($this->clock->nowNanoseconds())->toBe(69_999_999)
                ->and($this->manager->tryAcquireLease('unification:wait', 1))->toBeNull();
            return $operation;
        }
    };
    expect($middleware->execute($operation, $handler))->toBe($operation);
    expect($previous->isHeld())->toBeFalse();
    $next = $manager->tryAcquireLease('unification:wait', 100);
    expect($next)->not->toBeNull();
    expect($next->release())->toBeTrue();
});

it('does not execute a command when contention persists until the waiting deadline', function (): void {
    $clock = new ManualMonotonicClock();
    $sleep = new ManualSleeper($clock);
    $manager = new MemoryLockManager($clock);
    $holder = $manager->tryAcquireLease('unification:wait', 100);
    expect($holder)->not->toBeNull();
    $middleware = new ResourceLockMiddleware(
        $manager, new ReflectionCommandMetadataProvider(), new LockWaiter(10, $clock, $sleep),
    );
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->never())->method('handle');
    expect(fn () => $middleware->execute(Operation::create(new WaitingLeaseCommand()), $handler))
        ->toThrow(LockAcquisitionException::class, 'unification:wait');
    expect($clock->nowNanoseconds())->toBe(30_000_000)->and($holder->isHeld())->toBeTrue();
    expect($holder->release())->toBeTrue();
});

it('rejects reentrant work after expiry and never releases a successor lease', function (): void {
    $clock = new ManualMonotonicClock();
    $manager = new MemoryLockManager($clock);
    $middleware = new ResourceLockMiddleware($manager, new ReflectionCommandMetadataProvider());
    $operation = Operation::create(new ExpiringLeaseCommand());
    $nested = $this->createMock(OperationHandlerInterface::class);
    $nested->expects($this->never())->method('handle');
    $successor = null;
    $handler = new class (static function (OperationInterface $operation) use ($manager, $middleware, $nested, $clock, &$successor): OperationInterface {
        $clock->advance(10_000_000);
        $successor = $manager->tryAcquireLease('unification:expiry', 100);
        expect($successor)->not->toBeNull();
        return $middleware->execute($operation, $nested);
    }) implements OperationHandlerInterface {
        public function __construct(private Closure $callback) {}
        public function handle(OperationInterface $operation): OperationInterface { return ($this->callback)($operation); }
    };

    try {
        $middleware->execute($operation, $handler);
        test()->fail('Expected expired outer ownership to fail.');
    } catch (LockReleaseException $error) {
        expect($error->primaryFailure)->toBeInstanceOf(LockException::class)
            ->and($error->releaseFailure)->toBeInstanceOf(LockException::class);
    }
    expect($successor->isHeld())->toBeTrue();
    expect($successor->release())->toBeTrue();
    $terminal = $this->createStub(OperationHandlerInterface::class);
    $terminal->method('handle')->willReturnArgument(0);
    expect($middleware->execute($operation, $terminal))->toBe($operation);
});

it('reports lost ownership even if the command handler returns successfully', function (): void {
    $clock = new ManualMonotonicClock();
    $manager = new MemoryLockManager($clock);
    $middleware = new ResourceLockMiddleware($manager, new ReflectionCommandMetadataProvider());
    $handler = $this->createStub(OperationHandlerInterface::class);
    $handler->method('handle')->willReturnCallback(static function (OperationInterface $operation) use ($clock): OperationInterface {
        $clock->advance(10_000_000);
        return $operation;
    });
    try {
        $middleware->execute(Operation::create(new ExpiringLeaseCommand()), $handler);
        test()->fail('Expected expired ownership to be reported.');
    } catch (LockReleaseException $error) {
        expect($error->primaryFailure)->toBeNull()->and($error->releaseFailure)->toBeInstanceOf(LockException::class);
    }
    $new = $manager->tryAcquireLease('unification:expiry', 100);
    expect($new)->not->toBeNull();
    expect($new->release())->toBeTrue();
});
