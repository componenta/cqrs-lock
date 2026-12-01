<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Exception\LockKeyResolutionException;
use Componenta\CQRS\Command\Exception\LockReleaseException;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Lock\Attribute\Lock;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Lock('hook:{value}')]
final class LockHookedPropertyCommand
{
    public static int $reads = 0;

    public string $value {
        get {
            ++self::$reads;

            return 'computed';
        }
    }
}

function lockTestMetadata(Lock $lock): CommandMetadataProviderInterface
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

it('cleans up ownership after acquisition fails during the initial lease refresh', function (bool $cleanupFails): void {
    $cleanupFailure = $cleanupFails ? new RuntimeException('Store cleanup unavailable') : null;
    $store = new class ($cleanupFailure) extends InMemoryStore {
        public int $deletions = 0;
        private bool $firstRefresh = true;

        public function __construct(private readonly ?RuntimeException $cleanupFailure) {}

        public function putOffExpiration(Key $key, float $ttl): void
        {
            if ($this->firstRefresh) {
                $this->firstRefresh = false;
                throw new RuntimeException('Initial lease refresh unavailable');
            }
            parent::putOffExpiration($key, $ttl);
        }

        public function delete(Key $key): void
        {
            ++$this->deletions;
            if ($this->cleanupFailure !== null) {
                throw $this->cleanupFailure;
            }
            parent::delete($key);
        }
    };
    $handler = new class implements OperationHandlerInterface {
        public int $calls = 0;

        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->calls;
            return $operation;
        }
    };
    $middleware = new ResourceLockMiddleware(new LockFactory($store), lockTestMetadata(new Lock('audit:refresh', blocking: false)));
    $operation = Operation::create(new stdClass());

    try {
        $middleware->execute($operation, $handler);
        test()->fail('Expected acquisition to fail.');
    } catch (LockReleaseException $error) {
        expect($cleanupFails)->toBeTrue()
            ->and($error->primaryFailure)->toBeInstanceOf(LockAcquiringException::class)
            ->and($error->getPrevious())->toBe($error->primaryFailure)
            ->and($error->releaseFailure)->toBeInstanceOf(LockReleasingException::class)
            ->and($error->releaseFailure->getPrevious())->toBe($cleanupFailure);
    } catch (LockAcquiringException) {
        expect($cleanupFails)->toBeFalse();
    }

    expect($handler->calls)->toBe(0)->and($store->deletions)->toBe(1);
    if (!$cleanupFails) {
        expect($middleware->execute($operation, $handler))->toBe($operation)
            ->and($handler->calls)->toBe(1);
    }
})->with([false, true]);

it('rejects hooked lock-key properties without invoking their getters', function (): void {
    LockHookedPropertyCommand::$reads = 0;
    $middleware = new ResourceLockMiddleware(
        new LockFactory(new InMemoryStore()),
        lockTestMetadata(new Lock('hook:{value}')),
    );
    $handler = new class () implements OperationHandlerInterface {
        public bool $called = false;

        public function handle(OperationInterface $operation): OperationInterface
        {
            $this->called = true;

            return $operation;
        }
    };

    try {
        $middleware->execute(
            Operation::create(new LockHookedPropertyCommand()),
            $handler,
        );

        test()->fail('Expected lock-key resolution to reject a hooked property.');
    } catch (LockKeyResolutionException $exception) {
        expect($exception->getMessage())->toContain('stored property without hooks');
    }

    expect(LockHookedPropertyCommand::$reads)->toBe(0)
        ->and($handler->called)->toBeFalse();
});

it('preserves handler and lock release failures', function (): void {
    $primary = new RuntimeException('handler failed');
    $release = new RuntimeException('release failed');
    $store = new class ($release) implements Symfony\Component\Lock\PersistingStoreInterface {
        public function __construct(private readonly Throwable $releaseFailure)
        {
        }
        public function save(Symfony\Component\Lock\Key $key): void
        {
        }
        public function delete(Symfony\Component\Lock\Key $key): void
        {
            throw $this->releaseFailure;
        }
        public function exists(Symfony\Component\Lock\Key $key): bool
        {
            return true;
        }
        public function putOffExpiration(Symfony\Component\Lock\Key $key, float $ttl): void
        {
        }
    };
    $middleware = new ResourceLockMiddleware(
        new LockFactory($store),
        lockTestMetadata(new Lock('resource')),
    );
    $handler = new class ($primary) implements OperationHandlerInterface {
        public function __construct(private readonly Throwable $failure)
        {
        }

        public function handle(OperationInterface $operation): OperationInterface
        {
            throw $this->failure;
        }
    };

    try {
        $middleware->execute(Operation::create(new stdClass()), $handler);
        test()->fail('Expected combined lock failure.');
    } catch (LockReleaseException $exception) {
        expect($exception->primaryFailure)->toBe($primary)
            ->and($exception->releaseFailure->getPrevious())->toBe($release)
            ->and($exception->getPrevious())->toBe($primary);
    }
});

it('wraps a lock release failure after successful command execution', function (): void {
    $release = new RuntimeException('release failed');
    $store = new class ($release) implements Symfony\Component\Lock\PersistingStoreInterface {
        public function __construct(private readonly Throwable $releaseFailure)
        {
        }
        public function save(Symfony\Component\Lock\Key $key): void
        {
        }
        public function delete(Symfony\Component\Lock\Key $key): void
        {
            throw $this->releaseFailure;
        }
        public function exists(Symfony\Component\Lock\Key $key): bool
        {
            return true;
        }
        public function putOffExpiration(Symfony\Component\Lock\Key $key, float $ttl): void
        {
        }
    };
    $middleware = new ResourceLockMiddleware(
        new LockFactory($store),
        lockTestMetadata(new Lock('resource')),
    );
    $handler = new class () implements OperationHandlerInterface {
        public function handle(OperationInterface $operation): OperationInterface
        {
            return $operation;
        }
    };

    try {
        $middleware->execute(Operation::create(new stdClass()), $handler);
        test()->fail('Expected lock release failure.');
    } catch (LockReleaseException $exception) {
        expect($exception->primaryFailure)->toBeNull()
            ->and($exception->releaseFailure->getPrevious())->toBe($release)
            ->and($exception->getPrevious())->toBe($exception->releaseFailure);
    }
});


it('does not acquire a lock for commands without lock metadata', function (): void {
    $factory = new LockFactory(new InMemoryStore());
    $metadata = $this->createStub(CommandMetadataProviderInterface::class);
    $metadata->method('get')->willReturn(null);
    $operation = Operation::create(new stdClass());
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->once())->method('handle')->with($operation)->willReturn($operation);
    expect((new ResourceLockMiddleware($factory, $metadata))->execute($operation, $handler))->toBe($operation);
});

it('rejects unusable stored properties before acquiring a resource lock or invoking the handler', function (object $command, string $message): void {
    $factory = new LockFactory(new InMemoryStore());
    $middleware = new ResourceLockMiddleware($factory, lockTestMetadata(new Lock('{value}')));
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->never())->method('handle');
    expect(fn () => $middleware->execute(Operation::create($command), $handler))
        ->toThrow(LockKeyResolutionException::class, $message);
})->with([
    'missing property' => [new stdClass(), 'does not exist'],
    'static property' => [new class { public static string $value = 'static'; }, 'must not be static'],
    'uninitialized property' => [new class { public string $value; }, 'is not initialized'],
    'unsupported array' => [new class { public array $value = []; }, 'not convertible to string'],
    'empty resolved key' => [new class { public string $value = ''; }, 'resolved to empty string'],
]);

it('preserves the resolved key for nullable and Stringable properties', function (mixed $value, string $key): void {
    $store = new class extends InMemoryStore {
        public array $keys = [];

        public function save(Key $key): void
        {
            $this->keys[] = (string) $key;
            parent::save($key);
        }
    };
    $command = new readonly class ($value) {
        public function __construct(public mixed $value) {}
    };
    $operation = Operation::create($command);
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->once())->method('handle')->with($operation)->willReturn($operation);
    $middleware = new ResourceLockMiddleware(new LockFactory($store), lockTestMetadata(new Lock('audit:{value}')));

    expect($middleware->execute($operation, $handler))->toBe($operation)
        ->and($store->keys)->toBe([$key]);
})->with([
    'null' => [null, 'audit:null'],
    'stringable' => [new class implements Stringable {
        public function __toString(): string
        {
            return ' item ';
        }
    }, 'audit: item '],
]);

it('preserves a stored value conversion failure before acquiring a lock', function (): void {
    $failure = new DomainException('Conversion unavailable');
    $value = new readonly class ($failure) implements Stringable {
        public function __construct(private DomainException $failure) {}

        public function __toString(): string
        {
            throw $this->failure;
        }
    };
    $command = new readonly class ($value) {
        public function __construct(public Stringable $value) {}
    };
    $factory = $this->createMock(LockFactory::class);
    $factory->expects($this->never())->method('createLock');
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->never())->method('handle');
    $middleware = new ResourceLockMiddleware($factory, lockTestMetadata(new Lock('audit:{value}')));

    try {
        $middleware->execute(Operation::create($command), $handler);
        test()->fail('Expected property conversion to fail.');
    } catch (LockKeyResolutionException $error) {
        expect($error->getPrevious())->toBe($failure);
    }
});
