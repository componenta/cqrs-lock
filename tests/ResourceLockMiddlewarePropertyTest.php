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
use Componenta\CQRS\Tests\Support\RecordingLeaseManager;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LeaseManagerInterface;
use Componenta\Lock\LockException;
use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\MemoryLockManager;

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

it('propagates acquisition failures without invoking the handler or retrying uncertain ownership', function (bool $uncertain): void {
    $failure = $uncertain
        ? new IndeterminateLockException('Lease acquisition outcome unknown')
        : new LockException('Lease backend unavailable');
    $manager = $this->createMock(LeaseManagerInterface::class);
    $manager->expects($this->once())->method('tryAcquireLease')->willThrowException($failure);
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->never())->method('handle');
    $middleware = new ResourceLockMiddleware($manager, lockTestMetadata(new Lock('resource', waitMilliseconds: 100)));
    try {
        $middleware->execute(Operation::create(new stdClass()), $handler);
        test()->fail('Expected acquisition failure.');
    } catch (LockException $caught) {
        expect($caught)->toBe($failure);
    }
})->with([false, true]);

it('rejects hooked lock-key properties without invoking their getters', function (): void {
    LockHookedPropertyCommand::$reads = 0;
    $middleware = new ResourceLockMiddleware(
        new MemoryLockManager(static fn (): int => 0),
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

it('preserves release failure and any primary handler failure', function (bool $handlerFails): void {
    $primary = $handlerFails ? new RuntimeException('handler failed') : null;
    $release = new IndeterminateLockException('release outcome unknown');
    $lease = $this->createStub(LeaseInterface::class);
    $lease->method('release')->willThrowException($release);
    $manager = $this->createStub(LeaseManagerInterface::class);
    $manager->method('tryAcquireLease')->willReturn($lease);
    $middleware = new ResourceLockMiddleware($manager, lockTestMetadata(new Lock('resource', waitMilliseconds: 0)));
    $handler = $this->createStub(OperationHandlerInterface::class);
    if ($primary !== null) {
        $handler->method('handle')->willThrowException($primary);
    } else {
        $handler->method('handle')->willReturnArgument(0);
    }
    try {
        $middleware->execute(Operation::create(new stdClass()), $handler);
        test()->fail('Expected release failure.');
    } catch (LockReleaseException $error) {
        expect($error->primaryFailure)->toBe($primary)
            ->and($error->releaseFailure)->toBe($release)
            ->and($error->getPrevious())->toBe($primary ?? $release);
    }
})->with([false, true]);

it('does not acquire a lock for commands without lock metadata', function (): void {
    $factory = new MemoryLockManager(static fn (): int => 0);
    $metadata = $this->createStub(CommandMetadataProviderInterface::class);
    $metadata->method('get')->willReturn(null);
    $operation = Operation::create(new stdClass());
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->once())->method('handle')->with($operation)->willReturn($operation);
    expect((new ResourceLockMiddleware($factory, $metadata))->execute($operation, $handler))->toBe($operation);
});

it('rejects unusable stored properties before acquiring a resource lock or invoking the handler', function (object $command, string $message): void {
    $factory = new MemoryLockManager(static fn (): int => 0);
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
    $store = new RecordingLeaseManager();
    $command = new readonly class ($value) {
        public function __construct(public mixed $value) {}
    };
    $operation = Operation::create($command);
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->once())->method('handle')->with($operation)->willReturn($operation);
    $middleware = new ResourceLockMiddleware($store, lockTestMetadata(new Lock('audit:{value}')));

    expect($middleware->execute($operation, $handler))->toBe($operation)
        ->and($store->saved)->toBe([$key]);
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
    $factory = $this->createMock(LeaseManagerInterface::class);
    $factory->expects($this->never())->method('tryAcquireLease');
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
