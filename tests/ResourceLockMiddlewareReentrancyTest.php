<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Exception\LockAcquisitionException;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Lock\Attribute\Lock;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Lock\MemoryLockManager;

function reentrantLockTestMetadata(Lock $lock): CommandMetadataProviderInterface
{
    return new class ($lock) implements CommandMetadataProviderInterface {
        public function __construct(private readonly Lock $lock)
        {
        }

        public function get(object|string $command, string $attribute): ?object
        {
            return $attribute === Lock::class ? $this->lock : null;
        }
    };
}

it('treats nested dispatch of the same resource as reentrant', function (): void {
    $middleware = new ResourceLockMiddleware(
        new MemoryLockManager(new ManualMonotonicClock()),
        reentrantLockTestMetadata(new Lock('resource', waitMilliseconds: 0)),
    );
    $inner = new class () implements OperationHandlerInterface {
        public int $calls = 0;

        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->calls;

            return $operation;
        }
    };
    $outer = new class ($middleware, $inner) implements OperationHandlerInterface {
        public int $calls = 0;

        public function __construct(
            private readonly ResourceLockMiddleware $middleware,
            private readonly OperationHandlerInterface $inner,
        ) {
        }

        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->calls;
            $this->middleware->execute(Operation::create(new stdClass()), $this->inner);

            return $operation;
        }
    };

    $operation = Operation::create(new stdClass());

    expect($middleware->execute($operation, $outer))->toBe($operation)
        ->and($outer->calls)->toBe(1)
        ->and($inner->calls)->toBe(1);
});

it('keeps lock ownership isolated between fibers', function (): void {
    $middleware = new ResourceLockMiddleware(
        new MemoryLockManager(new ManualMonotonicClock()),
        reentrantLockTestMetadata(new Lock('resource', waitMilliseconds: 0)),
    );
    $holdingHandler = new class () implements OperationHandlerInterface {
        public function handle(OperationInterface $operation): OperationInterface
        {
            Fiber::suspend('locked');

            return $operation;
        }
    };
    $contender = new class () implements OperationHandlerInterface {
        public function handle(OperationInterface $operation): OperationInterface
        {
            return $operation;
        }
    };
    $fiber = new Fiber(
        fn (): OperationInterface => $middleware->execute(
            Operation::create(new stdClass()),
            $holdingHandler,
        ),
    );

    expect($fiber->start())->toBe('locked')
        ->and(fn () => $middleware->execute(Operation::create(new stdClass()), $contender))
        ->toThrow(LockAcquisitionException::class);

    $fiber->resume();

    expect($fiber->isTerminated())->toBeTrue();
});

it('holds the real lock throughout nested execution and releases it on success or failure', function (bool $fail): void {
    $factory = new MemoryLockManager(new ManualMonotonicClock());
    $middleware = new ResourceLockMiddleware(
        $factory,
        reentrantLockTestMetadata(new Lock('account:{id}', waitMilliseconds: 0)),
    );
    $command = new readonly class {
        public int $id;
        public function __construct() { $this->id = 42; }
    };
    $operation = Operation::create($command);
    $probe = static function () use ($factory): bool {
        $lock = $factory->tryAcquireLease('account:42', 1000);
        $acquired = $lock !== null;
        if ($lock !== null) {
            $lock->release();
        }

        return $acquired;
    };
    $failure = new DomainException('nested failure');
    $inner = new readonly class ($probe, $failure, $fail) implements OperationHandlerInterface {
        public function __construct(
            private Closure $probe,
            private Throwable $failure,
            private bool $fail,
        ) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            expect(($this->probe)())->toBeFalse();
            if ($this->fail) {
                throw $this->failure;
            }
            return $operation;
        }
    };
    $outer = new readonly class ($middleware, $inner, $probe) implements OperationHandlerInterface {
        public function __construct(
            private ResourceLockMiddleware $middleware,
            private OperationHandlerInterface $inner,
            private Closure $probe,
        ) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            expect(($this->probe)())->toBeFalse();
            try {
                return $this->middleware->execute($operation, $this->inner);
            } finally {
                expect(($this->probe)())->toBeFalse();
            }
        }
    };

    if ($fail) {
        try {
            $middleware->execute($operation, $outer);
            test()->fail('Expected nested failure.');
        } catch (DomainException $caught) {
            expect($caught)->toBe($failure);
        }
    } else {
        expect($middleware->execute($operation, $outer))->toBe($operation);
    }

    expect($probe())->toBeTrue();
    // A later call must acquire the lock, not inherit a stale reentrancy marker.
    $contender = $factory->tryAcquireLease('account:42', 1000);
    expect($contender)->not->toBeNull();
    try {
        expect(fn () => $middleware->execute($operation, $inner))
            ->toThrow(LockAcquisitionException::class);
    } finally {
        $contender->release();
    }
})->with([false, true]);


function reentrantLockHandler(Closure $callback): OperationHandlerInterface
{
    return new readonly class ($callback) implements OperationHandlerInterface {
        public function __construct(private Closure $callback) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            return ($this->callback)($operation);
        }
    };
}

it('retains independent resource ownership through three nested dispatches in the same execution context', function (bool $inFiber): void {
    $factory = new MemoryLockManager(new ManualMonotonicClock());
    $middleware = new ResourceLockMiddleware(
        $factory,
        reentrantLockTestMetadata(new Lock('resource:{id}', waitMilliseconds: 0)),
    );
    $first = Operation::create((object) ['id' => 1]);
    $second = Operation::create((object) ['id' => 2]);
    $terminal = reentrantLockHandler(static fn (OperationInterface $operation): OperationInterface => $operation);
    $probe = static function (int $id) use ($factory): bool {
        $lock = $factory->tryAcquireLease("resource:$id", 1000);
        $acquired = $lock !== null;
        if ($lock !== null) {
            $lock->release();
        }
        return $acquired;
    };
    $failure = new DomainException('nested failure');
    $run = static function () use ($middleware, $factory, $first, $second, $terminal, $probe, $failure): void {
        $inner = reentrantLockHandler(static function (OperationInterface $operation) use ($middleware, $first, $second, $terminal, $probe, $failure): OperationInterface {
            expect($probe(1))->toBeFalse()->and($probe(2))->toBeFalse();
            try {
                $middleware->execute($first, reentrantLockHandler(static fn (): never => throw $failure));
                test()->fail('Expected nested failure.');
            } catch (DomainException $caught) {
                expect($caught)->toBe($failure);
            }
            expect($middleware->execute($first, $terminal))->toBe($first)
                ->and($middleware->execute($second, $terminal))->toBe($second);
            return $operation;
        });
        $outer = reentrantLockHandler(static function (OperationInterface $operation) use ($middleware, $first, $second, $inner, $terminal, $probe): OperationInterface {
            expect($middleware->execute($second, $inner))->toBe($second)
                ->and($probe(2))->toBeTrue()
                ->and($probe(1))->toBeFalse()
                ->and($middleware->execute($first, $terminal))->toBe($first);
            return $operation;
        });

        expect($middleware->execute($first, $outer))->toBe($first)
            ->and($probe(1))->toBeTrue()
            ->and($probe(2))->toBeTrue();

        // In the same fiber/main context the next dispatch must really acquire
        // its lock, rather than using a leftover depth counter.
        foreach ([$first, $second] as $operation) {
            $contender = $factory->tryAcquireLease('resource:' . $operation->command->id, 1000);
            expect($contender)->not->toBeNull();
            try {
                expect(fn () => $middleware->execute($operation, $terminal))
                    ->toThrow(LockAcquisitionException::class);
            } finally {
                $contender->release();
            }
        }
    };
    if ($inFiber) {
        $fiber = new Fiber($run);
        $fiber->start();
        expect($fiber->isTerminated())->toBeTrue();
    } else {
        $run();
    }
    expect($probe(1))->toBeTrue()->and($probe(2))->toBeTrue();
})->with([false, true]);
