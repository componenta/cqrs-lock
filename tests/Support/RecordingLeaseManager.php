<?php

declare(strict_types=1);

namespace Componenta\CQRS\Tests\Support;

use Closure;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LeaseManagerInterface;
use Componenta\Lock\LockMode;
use Componenta\Lock\MemoryLockManager;

/** Records actual successful acquisitions and releases at the dependency boundary. */
final class RecordingLeaseManager implements LeaseManagerInterface
{
    /** @var list<string> */
    public array $saved = [];
    /** @var list<string> */
    public array $deleted = [];
    public readonly MemoryLockManager $manager;

    /** @param (Closure(): int)|null $clock */
    public function __construct(?Closure $clock = null)
    {
        $this->manager = new MemoryLockManager($clock ?? static fn (): int => 0);
    }

    public function tryAcquireLease(string $key, int $ttlMilliseconds, LockMode $mode = LockMode::Exclusive): ?LeaseInterface
    {
        $lease = $this->manager->tryAcquireLease($key, $ttlMilliseconds, $mode);
        if ($lease === null) {
            return null;
        }
        $this->saved[] = $key;
        return new class ($lease, $this) implements LeaseInterface {
            public readonly string $key;
            public readonly LockMode $mode;

            public function __construct(private LeaseInterface $lease, private RecordingLeaseManager $owner)
            {
                $this->key = $lease->key;
                $this->mode = $lease->mode;
            }
            public function isHeld(): bool { return $this->lease->isHeld(); }
            public function renew(int $ttlMilliseconds): bool { return $this->lease->renew($ttlMilliseconds); }
            public function release(): bool
            {
                $released = $this->lease->release();
                if ($released) {
                    $this->owner->deleted[] = $this->key;
                }
                return $released;
            }
        };
    }
}
