<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Middleware\Internal;

use Componenta\Lock\LeaseInterface;
use Fiber;
use WeakMap;

/** @internal Retains the outer ownership, independently for each execution context. */
final class LockExecutionState
{
    /** @var array<string, LeaseInterface> */
    private array $main = [];

    /** @var WeakMap<object, array<string, LeaseInterface>> */
    private WeakMap $fibers;

    public function __construct()
    {
        $this->fibers = new WeakMap();
    }

    public function get(string $key): ?LeaseInterface
    {
        $fiber = Fiber::getCurrent();
        return $fiber === null
            ? ($this->main[$key] ?? null)
            : (($this->fibers[$fiber] ?? [])[$key] ?? null);
    }

    public function enter(string $key, LeaseInterface $lease): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->main[$key] = $lease;
            return;
        }
        $locks = $this->fibers[$fiber] ?? [];
        $locks[$key] = $lease;
        $this->fibers[$fiber] = $locks;
    }

    public function leave(string $key): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            unset($this->main[$key]);
            return;
        }
        $locks = $this->fibers[$fiber] ?? [];
        unset($locks[$key]);
        if ($locks === []) {
            unset($this->fibers[$fiber]);
        } else {
            $this->fibers[$fiber] = $locks;
        }
    }
}
