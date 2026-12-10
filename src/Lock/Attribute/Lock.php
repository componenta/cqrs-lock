<?php

declare(strict_types=1);

namespace Componenta\CQRS\Lock\Attribute;

use Attribute;
use Closure;
use InvalidArgumentException;

/** @template TCommand of object */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Lock
{
    /** @var string|(Closure(TCommand): string) */
    public string|Closure $key;

    /** @param string|(Closure(TCommand): string) $key */
    public function __construct(
        string|Closure $key,
        public int $ttlMilliseconds = 300_000,
        public int $waitMilliseconds = 300_000,
    ) {
        if (is_string($key)) {
            $key = trim($key);

            if ($key === '') {
                throw new InvalidArgumentException('Lock key cannot be empty or whitespace');
            }
        }

        if ($ttlMilliseconds < 1) {
            throw new InvalidArgumentException('Lease TTL must be positive');
        }
        if ($waitMilliseconds < 0) {
            throw new InvalidArgumentException('Lease wait duration must be nonnegative');
        }

        $this->key = $key;
    }
}
