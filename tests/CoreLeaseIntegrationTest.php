<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Lock\Attribute\Lock;
use Componenta\Lock\MemoryLockManager;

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
