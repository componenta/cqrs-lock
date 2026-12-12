<?php

declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\ConfigFactory;
use Componenta\Config\ContainerValue;
use Componenta\Config\Exception\InvalidContainerValueException;
use Componenta\Config\ConfigKey;
use Componenta\Config\Environment;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Componenta\DI\ContainerFactory;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\CQRS\Lock\Attribute\Lock;
use Componenta\CQRS\Lock\ConfigProvider;
use Componenta\Lock\LeaseManagerInterface;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Lock\MemoryLockManager;

#[Lock('provider.contract', waitMilliseconds: 0)]
final class LockProviderCommand
{
}

#[Lock(static function (LockProviderCallbackCommand $command): string {
    ++$command->resolutions;

    return 'provider.contract';
}, waitMilliseconds: 0)]
final class LockProviderCallbackCommand
{
    public int $resolutions = 0;
}

it('uses discovered metadata to hold and release the configured lock', function (object $command): void {
    $locks = new MemoryLockManager(new ManualMonotonicClock());
    $composition = (new ConfigFactory())->create(
        new Environment([]),
        new \Componenta\CQRS\ConfigProvider(),
        new ConfigProvider(),
        static fn (): array => [ConfigKey::DEPENDENCIES => [ConfigKey::SERVICES => [LeaseManagerInterface::class => $locks]]],
    );
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $handler = new class ($locks) implements OperationHandlerInterface {
        public function __construct(private LeaseManagerInterface $locks)
        {
        }
        public function handle(OperationInterface $operation): OperationInterface
        {
            $probe = $this->locks->tryAcquireLease('provider.contract', 1000);
            $probe?->release();
            return $operation->withResult(new OperationResult($probe !== null));
        }
    };
    $result = $container->service(ResourceLockMiddleware::class)->execute(Operation::create($command), $handler);
    expect($result->result?->value)->toBeFalse();
    $probe = $locks->tryAcquireLease('provider.contract', 1000);
    expect($probe)->not->toBeNull();
    expect($probe->release())->toBeTrue();
    if ($command instanceof LockProviderCallbackCommand) {
        expect($command->resolutions)->toBe(1);
    }
})->with(['template' => [new LockProviderCommand()], 'callback' => [new LockProviderCallbackCommand()]]);


it('registers its factory and rejects invalid lock and metadata services', function (): void {
    $factoryClass = \Componenta\CQRS\Command\Factory\ResourceLockMiddlewareFactory::class;
    $config = (new ConfigProvider())();
    expect($config[ConfigKey::DEPENDENCIES][ConfigKey::FACTORIES][ResourceLockMiddleware::class])->toBe($factoryClass);

    $settings = new Config([], new Environment([]));
    $container = $this->createMock(\Psr\Container\ContainerInterface::class);
    $container->expects($this->once())->method('get')->with(LeaseManagerInterface::class)->willReturn(new stdClass());
    expect(fn () => (new $factoryClass())(new ContainerValue($container, $settings)))->toThrow(InvalidContainerValueException::class, LeaseManagerInterface::class);

    $container = $this->createStub(\Psr\Container\ContainerInterface::class);
    $container->method('get')->willReturnMap([
        [LeaseManagerInterface::class, new MemoryLockManager(new ManualMonotonicClock())],
        [\Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface::class, new stdClass()],
    ]);
    expect(fn () => (new $factoryClass())(new ContainerValue($container, $settings)))
        ->toThrow(InvalidContainerValueException::class, \Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface::class);
});
