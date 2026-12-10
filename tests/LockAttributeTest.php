<?php

declare(strict_types=1);

use Componenta\CQRS\Lock\Attribute\Lock;

it('normalizes the lock template and exposes millisecond lease and waiting defaults', function (): void {
    $lock = new Lock('  account:{id}  ');
    expect($lock->key)->toBe('account:{id}')
        ->and($lock->ttlMilliseconds)->toBe(300_000)
        ->and($lock->waitMilliseconds)->toBe(300_000);

    $custom = new Lock('account', ttlMilliseconds: 250, waitMilliseconds: 0);
    expect($custom->ttlMilliseconds)->toBe(250)->and($custom->waitMilliseconds)->toBe(0);
});

it('rejects empty and whitespace-only lock templates', function (string $key): void {
    expect(fn () => new Lock($key))->toThrow(InvalidArgumentException::class, 'empty or whitespace');
})->with(['', " \t\n"]);

it('rejects non-positive lease lifetimes', function (int $ttl): void {
    expect(fn () => new Lock('account', ttlMilliseconds: $ttl))->toThrow(InvalidArgumentException::class, 'positive');
    expect(fn () => new Lock(static fn (): string => 'account', ttlMilliseconds: $ttl))
        ->toThrow(InvalidArgumentException::class, 'positive');
})->with([0, -1]);

it('rejects negative wait durations and noninteger lifetimes', function (): void {
    expect(fn () => new Lock('account', waitMilliseconds: -1))->toThrow(InvalidArgumentException::class, 'nonnegative');
    expect(fn () => new Lock('account', ttlMilliseconds: 0.25))->toThrow(TypeError::class);
    expect(fn () => new Lock('account', ttlMilliseconds: INF))->toThrow(TypeError::class);
});


it('accepts the minimum positive lifetime with immediate acquisition', function (): void {
    foreach (['resource', static fn (): string => 'resource'] as $key) {
        $lock = new Lock($key, ttlMilliseconds: 1, waitMilliseconds: 0);
        expect($lock->ttlMilliseconds)->toBe(1)
            ->and($lock->waitMilliseconds)->toBe(0);
    }
});
