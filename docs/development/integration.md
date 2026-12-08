# Callable lock-key integration verification

## Verify the stable dependency graph

Use PHP 8.5.13 or any later 8.5 patch and Composer 2. Install with `composer update --prefer-dist`, then run `composer test` and `composer analyse`. The package uses the published CQRS 5 and Config 4 dependency graph. To check the minimum supported Symfony Lock version, run `composer update --with symfony/lock:8.1.0 --prefer-dist` before repeating both checks.

CI checks the latest stable dependency graph and the specified minimum dependency version on PHP 8.5.13 and the current 8.5 patch. Release commits on `main` use the same test and static analysis matrix.

## Original verification record, 2026-11-26

### Contract evidence

- Before the feature, the existing package tests passed on the migrated dependency graph: 25 tests, 112 assertions. The 15 new callback cases failed because the baseline `Lock` constructor accepted only strings.
- After implementing callback keys, the complete public test suite verifies native attributes, exact resource bytes, invalid results, exception identity, same-key callback/template reentrancy, Fiber contention, cleanup after handler failure, and real Config4/DI6 provider wiring.
- `composer analyse` checks production code and a typed command consumer at maximum level. `Lock<TCommand>` allows concrete command parameter types; no type-ignore baseline is used. Private trait callable scope is exercised by the runtime metadata tests.
- On the original verified graph: **42 tests / 226 assertions passed** with Symfony Lock **8.1.12**; maximum-level PHPStan passed, Composer strict validation passed, and all production platform requirements passed.
- The agreed minimum Symfony Lock **8.1.0** gate also passed **42 tests / 226 assertions** and maximum-level PHPStan on PHP 8.5.13. The working dependency graph was then restored to 8.1.12.
- The CI workflow YAML and declared PHP matrix were parsed, and the actual dependency-install recipe was executed locally. Remote Actions execution is separate from these local results.

### Lock/retry composition

The executable check uses native attributes, the real CQRS 5 `PipelineHandler`, and Symfony’s `InMemoryStore`. Run it from a fresh directory with both releases installed:

```bash
composer require componenta/cqrs-lock:4.0.0 componenta/cqrs-retry:4.0.0 --prefer-dist
mkdir integration
cp vendor/componenta/cqrs-lock/integration/lock-retry.php integration/
php integration/lock-retry.php vendor/componenta/cqrs-retry/src
```

Expected result:

| Order | Handler attempts | Condition decisions | Key resolutions | Acquisitions | Releases |
|---|---:|---|---:|---:|---:|
| Lock → Retry | 3 | `[1, 2]` | 1 | 1 | 1 |
| Retry → Lock | 3 | `[1, 2]` | 3 | 3 | 3 |

The check also proves that an independent lock contender fails during every handler attempt, the resource becomes available after the pipeline, every attempt sees the original operation, and the successful handler operation is returned exactly.
