# CQRS Lock consolidation

Status: implemented on the unification branch; functional and static matrix passed. Both pipeline orders passed; coverage and full mutation audit remain open; no release authorized.

The middleware directly consumes the released Componenta Lock 1.x lease manager and waiting policy. Symfony Lock and its store-specific acquisition/cleanup protocol have been removed. No compatibility alias or duplicate lease manager.

Contract: command resource leases remain exclusive; metadata owns the exact key, positive integer `ttlMilliseconds` (default 300000) and nonnegative integer `waitMilliseconds` (default 300000; 0 means immediate). This deliberately replaces float seconds and indefinite blocking with explicit bounded waiting, delegated to the core LockWaiter. No automatic renewal, unsafe retry after an indeterminate acquisition, or fencing guarantee. Resource keys must satisfy the core key contract. A surrounding Retry policy must explicitly decide how to handle uncertain acquisition and release failure after execution. Plain non-expiring file locks are not leases and must not be presented as such.

Public seams: `ResourceLockMiddleware::execute()` with a real MemoryLockManager and controlled clock (admission, ownership during handling, cleanup, Fiber isolation and metadata; not distributed durability); attribute construction and ConfigProvider/DI wiring retain their existing contract-test boundaries. Failure injection at the external lease-manager/ownership boundary checks propagation and combined failures without simulating the core algorithm.

Reentrant dispatch shares the existing acquisition within one execution context only. A known expired ownership must not authorize nested execution. A release reporting lost ownership must not be treated as a successful command result. The 64-bit platform requirement is explicit because the shared LockWaiter represents elapsed time in integer nanoseconds. The application still owns TTL selection and external fencing or transactional guarantees.

Stored properties of native PHP lazy objects may trigger lazy initialization while checking or reading the property. A failure from either operation is a LockKeyResolutionException preserving the original cause; no lease acquisition or handler invocation occurs. Successful initialization is allowed and the resulting stored value is used. This does not bypass the prohibition on virtual or hooked properties.
