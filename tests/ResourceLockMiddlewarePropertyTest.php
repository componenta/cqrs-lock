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
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LeaseManagerInterface;
use Componenta\Lock\LockException;
use Componenta\Lock\IndeterminateLockException;
use Componenta\Clock\ManualMonotonicClock;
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

#[Lock('hook:{value}')]
final class LockBackedHookPropertyCommand
{
    public static int $reads = 0;

    public string $value = 'stored' {
        get {
            ++self::$reads;

            return $this->value;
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

it('rejects virtual and backed hooked properties before reading or acquiring the key', function (string $commandClass): void {
    $commandClass::$reads = 0;
    $manager = new MemoryLockManager(new ManualMonotonicClock());
    $middleware = new ResourceLockMiddleware(
        $manager,
        lockTestMetadata(new Lock('hook:{value}', waitMilliseconds: 0)),
    );
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->never())->method('handle');

    try {
        $middleware->execute(Operation::create(new $commandClass()), $handler);
        test()->fail('Expected lock-key resolution to reject a hooked property.');
    } catch (LockKeyResolutionException $exception) {
        expect($exception->getMessage())->toContain('stored property without hooks', $commandClass, "'value'");
    }

    expect($commandClass::$reads)->toBe(0);
    foreach (['hook:computed', 'hook:stored'] as $key) {
        $probe = $manager->tryAcquireLease($key, 1);
        expect($probe)->not->toBeNull();
        expect($probe->release())->toBeTrue();
    }
})->with([
    'virtual getter' => [LockHookedPropertyCommand::class],
    'backed getter' => [LockBackedHookPropertyCommand::class],
]);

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
    $factory = new MemoryLockManager(new ManualMonotonicClock());
    $metadata = $this->createStub(CommandMetadataProviderInterface::class);
    $metadata->method('get')->willReturn(null);
    $operation = Operation::create(new stdClass());
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->once())->method('handle')->with($operation)->willReturn($operation);
    expect((new ResourceLockMiddleware($factory, $metadata))->execute($operation, $handler))->toBe($operation);
});

it('rejects unusable stored properties before acquiring a resource lock or invoking the handler', function (object $command, string $message): void {
    $factory = new MemoryLockManager(new ManualMonotonicClock());
    $middleware = new ResourceLockMiddleware($factory, lockTestMetadata(new Lock('{value}')));
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->never())->method('handle');
    try {
        $middleware->execute(Operation::create($command), $handler);
        test()->fail('Expected resource key resolution failure.');
    } catch (LockKeyResolutionException $failure) {
        expect($failure->getMessage())->toContain($message, $command::class);
        if ($message !== 'resolved to empty string') {
            expect($failure->getMessage())->toContain("'value'");
        }
    }
})->with([
    'missing property' => [new stdClass(), 'does not exist'],
    'static property' => [new class { public static string $value = 'static'; }, 'must not be static'],
    'uninitialized property' => [new class { public string $value; }, 'is not initialized'],
    'unsupported array' => [new class { public array $value = []; }, 'not convertible to string'],
    'empty resolved key' => [new class { public string $value = ''; }, 'resolved to empty string'],
]);

it('holds the lease for the exact canonical key of a stored value', function (mixed $value, string $key): void {
    $manager = new MemoryLockManager(new ManualMonotonicClock());
    $command = new readonly class ($value) {
        public function __construct(public mixed $value) {}
    };
    $operation = Operation::create($command);
    $handler = new class ($manager, $key) implements OperationHandlerInterface {
        public function __construct(private MemoryLockManager $manager, private string $key) {}

        public function handle(OperationInterface $operation): OperationInterface
        {
            // An independent attempt for the expected resource must contend
            // while the command is executing, not just after acquisition.
            expect($this->manager->tryAcquireLease($this->key, 1))->toBeNull();
            return $operation;
        }
    };
    $middleware = new ResourceLockMiddleware($manager, lockTestMetadata(new Lock('audit:{value}', waitMilliseconds: 0)));

    expect($middleware->execute($operation, $handler))->toBe($operation);
    $probe = $manager->tryAcquireLease($key, 1);
    expect($probe)->not->toBeNull();
    expect($probe->release())->toBeTrue();
})->with([
    'null' => [null, 'audit:null'],
    'true' => [true, 'audit:true'],
    'false' => [false, 'audit:false'],
    'zero' => [0, 'audit:0'],
    'negative integer' => [-42, 'audit:-42'],
    'decimal' => [1.25, 'audit:1.25'],
    'literal string' => ['001', 'audit:001'],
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


final class LazyLockPropertyCommand
{
    public string $value = 'resource';
}

it('preserves a lazy command initialization failure as a resource-key resolution error', function (bool $proxy): void {
    $failure = new DomainException('Lazy command initialization failed.');
    $reflection = new ReflectionClass(LazyLockPropertyCommand::class);
    $initializer = static fn (): never => throw $failure;
    $command = $proxy
        ? $reflection->newLazyProxy($initializer)
        : $reflection->newLazyGhost($initializer);
    $manager = $this->createMock(LeaseManagerInterface::class);
    $manager->expects($this->never())->method('tryAcquireLease');
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->never())->method('handle');
    $middleware = new ResourceLockMiddleware($manager, lockTestMetadata(new Lock('audit:{value}', waitMilliseconds: 0)));

    try {
        $middleware->execute(Operation::create($command), $handler);
        test()->fail('Expected the lazy property read to fail.');
    } catch (LockKeyResolutionException $error) {
        expect($error->getPrevious())->toBe($failure)
            ->and($error->getMessage())->toContain('Cannot read property', "'value'", LazyLockPropertyCommand::class, 'Lazy command initialization failed.');
    }
})->with(['ghost' => [false], 'proxy' => [true]]);


it('resolves a successfully initialized lazy property before acquiring its exact resource', function (bool $proxy): void {
    $initializations = 0;
    $reflection = new ReflectionClass(LazyLockPropertyCommand::class);
    if ($proxy) {
        $command = $reflection->newLazyProxy(static function () use (&$initializations): LazyLockPropertyCommand {
            ++$initializations;
            $actual = new LazyLockPropertyCommand();
            $actual->value = 'initialized';
            return $actual;
        });
    } else {
        $command = $reflection->newLazyGhost(static function (LazyLockPropertyCommand $object) use (&$initializations): void {
            ++$initializations;
            $object->value = 'initialized';
        });
    }
    $manager = new MemoryLockManager(new ManualMonotonicClock());
    $middleware = new ResourceLockMiddleware($manager, lockTestMetadata(new Lock('audit:{value}', waitMilliseconds: 0)));
    $operation = Operation::create($command);
    $handler = new class ($manager, $operation) implements OperationHandlerInterface {
        public function __construct(private MemoryLockManager $manager, private OperationInterface $original) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            expect($operation)->toBe($this->original)
                ->and($this->manager->tryAcquireLease('audit:initialized', 1))->toBeNull();
            return $operation;
        }
    };
    expect($middleware->execute($operation, $handler))->toBe($operation)
        ->and($initializations)->toBe(1);
    $probe = $manager->tryAcquireLease('audit:initialized', 1);
    expect($probe)->not->toBeNull();
    expect($probe->release())->toBeTrue();
})->with(['ghost' => [false], 'proxy' => [true]]);
