<?php

declare(strict_types=1);

use Componenta\Config\ConfigFactory;
use Componenta\Config\ConfigKey;
use Componenta\Config\Environment;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Lock\Attribute\Lock;
use Componenta\CQRS\Lock\ConfigProvider;
use Componenta\DI\ContainerFactory;
use Componenta\Lock\LeaseManagerInterface;
use Componenta\Lock\MemoryLockManager;

if (PHP_VERSION_ID !== 80513 || PHP_INT_SIZE !== 8) {
    throw new RuntimeException('Expected PHP 8.5.13 x64, got ' . PHP_VERSION . '.');
}

$autoload = $argv[1] ?? throw new InvalidArgumentException('Expected the consumer autoloader path.');
$lock = json_decode(file_get_contents(dirname($autoload, 2) . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
$required = ['componenta/config', 'componenta/cqrs', 'componenta/lock'];
foreach ($lock['packages'] as $package) {
    $name = $package['name'];
    if (!str_starts_with($name, 'componenta/') || $name === 'componenta/cqrs-lock') {
        continue;
    }
    if (($package['dist']['type'] ?? null) !== 'zip'
        || preg_match('/\Av?[0-9]+\.[0-9]+\.[0-9]+\z/', $package['version']) !== 1) {
        throw new RuntimeException('Expected a published release archive for ' . $name . '.');
    }
    printf("%s %s %s\n", $name, $package['version'], $package['dist']['reference']);
    $required = array_diff($required, [$name]);
}
if ($required !== [] || $lock['packages-dev'] !== []) {
    throw new RuntimeException('Unexpected production dependency graph.');
}

require $autoload;

#[Lock('invoice:{id}', waitMilliseconds: 0)]
final readonly class PublishedRuntimeInvoice
{
    public function __construct(public int $id) {}
}

$manager = new MemoryLockManager();
$composition = (new ConfigFactory())->create(
    new Environment([]),
    new \Componenta\CQRS\ConfigProvider(),
    new ConfigProvider(),
    static fn (): array => [ConfigKey::DEPENDENCIES => [ConfigKey::SERVICES => [LeaseManagerInterface::class => $manager]]],
);
$container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
$middleware = $container->service(ResourceLockMiddleware::class);
$operation = Operation::create(new PublishedRuntimeInvoice(17));
$handler = new class ($manager) implements OperationHandlerInterface {
    public function __construct(private LeaseManagerInterface $leases) {}

    public function handle(OperationInterface $operation): OperationInterface
    {
        if ($this->leases->tryAcquireLease('invoice:17', 1000) !== null) {
            throw new RuntimeException('The operation did not hold its resource lease.');
        }
        return $operation;
    }
};

if ($middleware->execute($operation, $handler) !== $operation) {
    throw new RuntimeException('The operation identity changed.');
}
$successor = $manager->tryAcquireLease('invoice:17', 1000);
if ($successor === null || !$successor->release()) {
    throw new RuntimeException('The completed operation did not release its lease.');
}
printf("CQRS Lock published dependency integration passed on PHP %s.\n", PHP_VERSION);
