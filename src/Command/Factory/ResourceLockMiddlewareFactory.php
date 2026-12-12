<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use Componenta\Lock\LeaseManagerInterface;

final class ResourceLockMiddlewareFactory
{
    public function __invoke(ContainerValue $container): ResourceLockMiddleware
    {
        return new ResourceLockMiddleware(
            leases: $container->service(LeaseManagerInterface::class),
            metadata: $container->service(CommandMetadataProviderInterface::class),
        );
    }
}
