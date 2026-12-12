# Componenta CQRS Lock

Resource locking for CQRS commands using string templates or native PHP callbacks in `#[Lock]`.

[Русская документация](README.ru.md)

## Requirements and registration

Requires 64-bit PHP **8.5.13+**, Componenta CQRS **5**, Componenta Config **4.1**, and Componenta Lock **2.x**. This branch is an unreleased breaking consolidation.

`ResourceLockMiddlewareFactory` accepts `Componenta\Config\ContainerValue`. It checks `LeaseManagerInterface` and `CommandMetadataProviderInterface` when resolving the middleware.

```bash
composer require componenta/cqrs-lock
```

Register the providers, register an implementation of `Componenta\Lock\LeaseManagerInterface` in the container, and add `Componenta\CQRS\Command\Middleware\ResourceLockMiddleware` to the command middleware chain:

```php
return [
    new Componenta\CQRS\ConfigProvider(),
    new Componenta\CQRS\Lock\ConfigProvider(),
];
```

The factory uses the configured lease manager and CQRS `CommandMetadataProviderInterface`. The default metadata provider caches reflection descriptors and creates a new attribute on every lookup. Callback bodies run during dispatch, after metadata lookup, before lock acquisition.

## Template keys

```php
use Componenta\CQRS\Lock\Attribute\Lock;

#[Lock('account:{accountId}', ttlMilliseconds: 30_000, waitMilliseconds: 0)]
final readonly class RebuildAccount
{
    public function __construct(public int $accountId) {}
}
```

String keys retain the existing template behavior. Outer whitespace is trimmed when constructing the attribute. Placeholders refer to initialized, non-static stored properties without PHP property hooks. Null becomes `"null"`, booleans become `"true"` or `"false"`, and scalar or `Stringable` values become strings. Missing, static, uninitialized, hooked, and unsupported properties fail key resolution.

## Callback keys

Use a callback when a resource key requires several values or application-specific normalization:

```php
use Componenta\CQRS\Lock\Attribute\Lock;

#[Lock(self::resourceKey(...), ttlMilliseconds: 30_000, waitMilliseconds: 0)]
final readonly class RebuildProduct
{
    public function __construct(
        public int $tenantId,
        public int $productId,
    ) {}

    private static function resourceKey(self $command): string
    {
        return 'product:' . $command->tenantId . ':' . $command->productId;
    }
}
```

The callback receives the exact command object and must return a nonblank string. Each middleware entry evaluates it once, including a reentrant entry. The returned string is used exactly: whitespace is preserved, `"0"` is valid, and braces are literal. The middleware does not interpolate, hash, prefix, or memoize callback results. It keeps the resolved key for that entry even if the handler later changes the command.

Inline declarations can use a capture-free static closure:

```php
#[Lock(static function (RebuildProduct $command): string {
    return 'product:' . $command->tenantId . ':' . $command->productId;
})]
final readonly class RebuildProduct
{
    public function __construct(public int $tenantId, public int $productId) {}
}
```

PHP 8.5 attribute arguments support `static function` and first-class function/static-method callables. Arrow functions (`fn` and `static fn`) are not supported in these constant expressions. PHP 8.5.13 is the minimum because it fixes trait first-class-callable scope and visibility. Native private method scope is preserved; callbacks are not reconstructed from method names.

The public key type is `string|Closure`. A string always means a template, including a string that names a PHP function. Programmatic metadata can supply a `Closure`; arbitrary callable arrays and invokable objects must be converted explicitly. A callback needs no container registration or parameter autowiring.

## Execution and failures

| Setting | Default | Meaning |
|---|---|---|
| `key` | Required | String template or `Closure(object): string`. |
| `ttlMilliseconds` | `300_000` | Positive integer lease lifetime in milliseconds. |
| `waitMilliseconds` | `300_000` | Nonnegative bounded wait; zero attempts immediately. |

A callback exception, invalid result type or blank result raises `LockKeyResolutionException` before acquisition. The exact resolved key must also satisfy the core contract (1–512 bytes, no ASCII controls); core validation failures propagate. The manager owns acquisition and its cleanup, and operational or indeterminate failures propagate without retry. A confirmed contention timeout raises `LockAcquisitionException`.

Only exclusive leases are acquired. The core `LockWaiter` owns waiting; an application may supply a custom waiter via the middleware constructor. A non-expiring file lock is not a lease. For shared workers choose a real shared lease manager, not the process-local memory reference.

Same-key nested dispatch shares the original lease only in the same execution context and only if it is still held; a nested dispatch does not extend its TTL. Independent Fibers must acquire their own leases. Release is conditional on the original ownership. A failed release or known loss of ownership raises `LockReleaseException`, preserving any primary handler error.

## Middleware order

The application controls middleware order. Placing policy before the lock avoids acquisition for commands that policy rejects. A policy inside the lock runs within the locked section.

`ResourceLockMiddleware → RetryMiddleware` holds one lock across the retry attempts. `RetryMiddleware → ResourceLockMiddleware` resolves and acquires the key on each attempt. The callback does not add another lock or retry layer.

The middleware does not refresh a lease during execution. Choose a TTL suitable for the entire protected section; the lease may expire while the handler runs. Neither ownership inspection nor a successful release guarantees fencing or rollback of external effects. Use transactional or fenced operations where required. A surrounding retry policy must not blindly retry indeterminate acquisition or a release failure after the command has run.

## Development

Run `composer test` and `composer analyse`. The [implementation specification](docs/specifications/attribute-callbacks.md) describes the callback contract and acceptance cases; [integration verification](docs/development/integration.md) records dependency revisions and reproducible development setup.

Lock ^2.0 and Clock ^2.1 are provisional unpublished dependencies tested via exact local source fixtures. The middleware uses the same lease and waiting contracts; controlled tests inject the shared Clock objects instead of closure timing arguments.
