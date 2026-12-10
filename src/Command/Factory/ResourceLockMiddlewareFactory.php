<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\Middleware\ResourceLockMiddleware;
use LogicException;
use Psr\Container\ContainerInterface;
use Componenta\Lock\LeaseManagerInterface;

final class ResourceLockMiddlewareFactory
{
    public function __invoke(ContainerInterface $container): ResourceLockMiddleware
    {
        $leases = $container->get(LeaseManagerInterface::class);

        if (!$leases instanceof LeaseManagerInterface) {
            throw new LogicException(sprintf(
                'Container entry "%s" must implement %s.',
                LeaseManagerInterface::class,
                LeaseManagerInterface::class,
            ));
        }

        $metadata = $container->get(CommandMetadataProviderInterface::class);

        if (!$metadata instanceof CommandMetadataProviderInterface) {
            throw new LogicException(sprintf(
                'Container entry "%s" must implement %s.',
                CommandMetadataProviderInterface::class,
                CommandMetadataProviderInterface::class,
            ));
        }

        return new ResourceLockMiddleware(
            leases: $leases,
            metadata: $metadata,
        );
    }
}
