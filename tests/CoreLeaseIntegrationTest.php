<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Lock\Attribute\Lock;
use Componenta\Lock\MemoryLockManager;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\LockException;
use Componenta\CQRS\Command\Exception\LockAcquisitionException;
use Componenta\CQRS\Command\Exception\LockReleaseException;

#[Lock('unification:resource')]
final class UnifiedLockCommand {}

it('holds the exclusive core lease throughout command handling and releases the same ownership', function (): void {
    $manager = new MemoryLockManager(static fn (): int => 0);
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
    $time = 0;
    $now = static function () use (&$time): int { return $time; };
    $sleep = static function (int $nanoseconds) use (&$time): void { $time += $nanoseconds; };
    $manager = new MemoryLockManager($now);
    $previous = $manager->tryAcquireLease('unification:wait', 15);
    expect($previous)->not->toBeNull();
    $waiter = new LockWaiter(10, $now, $sleep);
    $middleware = new ResourceLockMiddleware($manager, new ReflectionCommandMetadataProvider(), $waiter);
    $operation = Operation::create(new WaitingLeaseCommand());
    $handler = new class ($manager, $now) implements OperationHandlerInterface {
        public function __construct(private MemoryLockManager $manager, private Closure $now) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            expect(($this->now)())->toBe(20_000_000);
            expect($this->manager->tryAcquireLease('unification:wait', 1))->toBeNull();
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
    $time = 0;
    $now = static function () use (&$time): int { return $time; };
    $sleep = static function (int $nanoseconds) use (&$time): void { $time += $nanoseconds; };
    $manager = new MemoryLockManager($now);
    $holder = $manager->tryAcquireLease('unification:wait', 100);
    expect($holder)->not->toBeNull();
    $middleware = new ResourceLockMiddleware(
        $manager, new ReflectionCommandMetadataProvider(), new LockWaiter(10, $now, $sleep),
    );
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->never())->method('handle');
    expect(fn () => $middleware->execute(Operation::create(new WaitingLeaseCommand()), $handler))
        ->toThrow(LockAcquisitionException::class, 'unification:wait');
    expect($time)->toBe(30_000_000)->and($holder->isHeld())->toBeTrue();
    expect($holder->release())->toBeTrue();
});

it('rejects reentrant work after expiry and never releases a successor lease', function (): void {
    $time = 0;
    $now = static function () use (&$time): int { return $time; };
    $manager = new MemoryLockManager($now);
    $middleware = new ResourceLockMiddleware($manager, new ReflectionCommandMetadataProvider());
    $operation = Operation::create(new ExpiringLeaseCommand());
    $nested = $this->createMock(OperationHandlerInterface::class);
    $nested->expects($this->never())->method('handle');
    $successor = null;
    $handler = new class (static function (OperationInterface $operation) use ($manager, $middleware, $nested, &$time, &$successor): OperationInterface {
        $time = 10_000_000;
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
    $time = 0;
    $manager = new MemoryLockManager(static function () use (&$time): int { return $time; });
    $middleware = new ResourceLockMiddleware($manager, new ReflectionCommandMetadataProvider());
    $handler = $this->createStub(OperationHandlerInterface::class);
    $handler->method('handle')->willReturnCallback(static function (OperationInterface $operation) use (&$time): OperationInterface {
        $time = 10_000_000;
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
