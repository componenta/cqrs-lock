# Callable lock-key integration verification

## Verify the stable dependency graph

Use PHP 8.5.13 or any later 8.5 patch and Composer 2. Install with `composer update --prefer-dist`, then run `composer test` and `composer analyse`. The unified package uses published CQRS 5, Config 4 and Lock 1.x. Check the minimum core Lock version with `composer update --with componenta/lock:1.0.0 --prefer-dist` before repeating both checks.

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

The executable check uses native attributes, the real CQRS pipeline and the core memory lease manager. From the current CQRS Lock checkout with Composer development dependencies installed, run `php integration/lock-retry.php vendor/componenta/cqrs-retry/src` against the installed stable development dependency `componenta/cqrs-retry:^4.0`. CI runs the same command after the standard suite. The previous Symfony measurements above are historical; this script requires the consolidated branch.

Expected result:

| Order | Handler attempts | Condition decisions | Key resolutions | Acquisitions | Releases |
|---|---:|---|---:|---:|---:|
| Lock → Retry | 3 | `[1, 2]` | 1 | 1 | 1 |
| Retry → Lock | 3 | `[1, 2]` | 3 | 3 | 3 |

The check also proves that an independent lock contender fails during every handler attempt, the resource becomes available after the pipeline, every attempt sees the original operation, and the successful handler operation is returned exactly.

## Unified core lease verification (2026-12-10)

- RED at `5f721a16c6a86f2ce95ff4e8a90f4b181326b27b`: 47 passed, one new core integration failed at the Symfony-only constructor; four configurations reproduced the expected failure ([run](https://github.com/componenta/cqrs-lock/actions/runs/48582810415)).
- Core integration and migration at `4944286f87059cd3eea60027a6db715c3042cc6f`: 52 tests, 274 assertions, all four PHP 8.5.13/current 8.5 and minimum/latest Lock configurations passed. PHPStan MAX, stable lock verification, platform check and Composer audit passed ([run](https://github.com/componenta/cqrs-lock/actions/runs/48583733634)). This is functional and static evidence, not a coverage or mutation measurement.
- The current follow-up CI adds the stable Retry development dependency and both middleware order checks. Its results are tracked independently. No version published.

The [pipeline verification](https://github.com/componenta/cqrs-lock/actions/runs/48584068730) at `85e9a5717a17fcc9fb0366939d3aba791d1f6654` passed all four configurations. The two real pipeline orders returned the exact successful operation; Lock→Retry acquired/released once across three attempts, Retry→Lock acquired/released three times. No release job ran.

The follow-up quality job measures statement coverage and Pest's full-source mutation profile using PHP 8.5.13 and released Lock 1.0.0. Both are measured against the unchanged normal contract suite. No mutation exclusions, threshold reductions, or coverage-only success claims. The initial result establishes a baseline; further test changes must target observable contracts.

Initial full-source Pest mutation baseline (`30ab0a8`, [run](https://github.com/componenta/cqrs-lock/actions/runs/48588238435)): 96.7% statement coverage; 94/128 detected mutants (73.44%), 28 untested, 6 uncovered. The follow-up audit strengthens public contract cases for the minimum TTL, backed vs virtual property hooks, exact scalar-key ownership and diagnostic context. No production changes or mutation exclusions. Uncovered defensive reflection-read exceptions and purely textual mutations are tracked separately; no synthetic private-method calls or assertion of arbitrary formatting to inflate the score.

Follow-up [full audit](https://github.com/componenta/cqrs-lock/actions/runs/48588895974) at `bf7a7af467bcf28bee65a2fe9d463ef7505ef94e`: all four verification configurations and the quality job passed; 60 tests / 322 assertions; 96.7% statement coverage; 111/128 detected mutations (86.72%, previously 94/128, 73.44%), 11 untested and 6 uncovered, no timeouts. Remaining generated mutations: nine reorder diagnostic text fragments without changing the exception type or the presence of the documented context; two alter the numeric code of LockKeyResolutionException; six affect diagnostic construction on the unexercised defensive ReflectionProperty::getValue failure path. The latter is not proven unreachable across all supported environments. No mutation is excluded or credited as detected. The 90% target remains unmet; the quality job currently measures the baseline rather than enforcing a new release gate. No production implementation was changed in this test-only follow-up.


## Integration with the unified Retry and Clock contracts

The next CQRS Retry major (^5.0) is a provisional development dependency. CI uses exact unpublished Retry `608036b30daedcfa3f850687c603f912179f9f90` and CQRS Retry `99082aa9d97564aad11d48dabd26bd396443169d` source fixtures; the other dependencies remain stable. The tracked manifest contains no development repositories or aliases. The existing pipeline test now uses the new Retry attribute and real shared RetryExecutor with the same ManualMonotonicClock as the memory lease manager. Three attempts each perform 2 ms of work, separated by two 4 ms waits, with a 20 ms admission budget and 100 ms lease. Both middleware orders verify the actual exclusion state during handler work AND waits, exact operation identity and ownership release. This test assumes a lease sufficient for the entire protected section; it adds no automatic lease renewal or fencing guarantee. No release authorized.

The shared-clock topology verification at `f545256` passed all four configurations ([CI](https://github.com/componenta/cqrs-lock/actions/runs/48611403963)): 60 tests / 322 assertions; three exact attempts in each order, 4 ms + 4 ms waits, 14 ms total virtual elapsed time, verified ownership during both work and waits. The next verification pins the latest audited Retry and CQRS Retry fixture commits, `40005b33c949eb5ee9ae81e499044455925ebcf2` and `1ad06e147febe0905168cbaf0d12d368ee9115fc`.

### Native lazy command initialization

RED at `bf3f20bd539fd7c5d3d0bdd8c04f354ceb6236db` ([run](https://github.com/componenta/cqrs-lock/actions/runs/48616561823)): 60 previous tests passed; both actual PHP lazy-object cases failed with the unwrapped initializer DomainException. ReflectionProperty::isInitialized() can execute lazy initialization before the existing getValue() exception guard. The fix treats both operations as one resource-read boundary and preserves the exact original throwable in LockKeyResolutionException. A successfully initialized ghost or proxy retains the original operation, exact resolved key, and normal acquisition/release behavior. No synthetic reflection double or forced private error path is used.

## Current unified retry and interrupted waiting

The lazy-object fix at `b111308308bda37b752cb9acb5ad61e924a8483c` passed all five CI jobs ([run](https://github.com/componenta/cqrs-lock/actions/runs/48616986855)): 64 tests / 348 assertions, 100% statement coverage, 112/123 strict mutants (91.06%, no timeouts). Native lazy ghost/proxy failures are projected to LockKeyResolutionException with the original initializer cause.

This revision pins unpublished Retry `27aeb1ab0cac219f75712794cb91d4bf05ceac80`, CQRS Retry `6642341ed2c6948ba23b887f99ae8f0882da7ae5` and Clock `636aa2d4273f0a0658f1a0410acaeb2fcc4755a6` via exact CI-only local source fixtures. The existing two pipeline orders are each exercised with complete and interrupted waits. Each 4 ms interval is either completed directly or interrupted after 1.5 ms and completed by a second request for the remaining 2.5 ms. The real lease manager is probed on every request. Three handler starts at 0, 6 and 12 ms, terminal elapsed time 14 ms, exact returned operation, classification and ownership counts must remain identical in both modes. The test verifies cross-library composition; independent numeric boundary behavior is tested in Retry and Clock. The Clock ^2.1 development constraint is provisional; no release authorized.

Final [integration and quality run](https://github.com/componenta/cqrs-lock/actions/runs/48635970921) at `bfa85cf25f14f3113944359896532773c59a7e7b`: all five jobs passed, 64 tests / 348 assertions, PHPStan MAX, 100% statement coverage, 112/123 strict mutations (91.06%, no timeouts). All four pipeline scenarios returned the exact result. Complete waits requested [4000, 4000] microseconds; interrupted waits requested [4000, 2500, 4000, 2500] microseconds, with the first request of each pair actually advancing only 1500 microseconds. The attempt starts and total virtual elapsed time remained [0, 6, 12] ms and 14 ms. Lock outside Retry held one lease across all attempts and waits; Retry outside Lock acquired/released three leases and allowed independent acquisition during every wait. Publication skipped. No production code change in this integration slice.

## Lock / Clock constructor consolidation

The new Lock core `bc2a5a90995fcc4bd04f8ad759f7697c7d15fa8e` uses shared Clock interfaces and integer-only monotonic validation. The provisional Lock ^2.0 requirement reflects the removed closure constructors; Clock ^2.1 is pinned to `b0ca06ebc4af660e70e533ab1a8528a4d7e50cb9`. The disposable CI checkout permits only exact Lock, Clock, Retry and CQRS Retry path fixtures, retaining stable ZIP dependencies elsewhere and a minimum Backoff 1.0.0 matrix. Test fixtures now use real ManualMonotonicClock and ManualSleeper, including the four topology cases. The waiting-lease case asserts ownership at acquisition plus 49,999,999 ns (one nanosecond before the configured 50 ms lifetime expires), distinguishing TTL from time spent waiting. The core [contracts](https://github.com/componenta/lock/actions/runs/48646130757) and [quality audit](https://github.com/componenta/lock/actions/runs/48646130808) passed 45 cases / 355 assertions, 176/180 coverage lines (97.78%), 209/225 strict mutants (92.89%, no timeouts), eight fork checks and the independent 100,000-operation model. No middleware production changes or release authorized.

## Shared Clock fixture alignment

The candidate combined Lock/Retry matrix pins Clock `728700c39c9524abb3e13b954aab1b21bdd35151` instead of `b0ca06ebc4af660e70e533ab1a8528a4d7e50cb9` to exercise shared raw-reading validation and the integer fast path. The exact-source guards include MonotonicReading and MonotonicClock. The source revisions of the Lock, Retry and CQRS Retry cores, the four topology cases and the stable-dependency and mutation checks remain unchanged. Historical results remain attached to their original revisions. Acceptance requires a successful new CI run; no release is authorized.

## Default Retry policy and repeated pipeline dispatch

The exact CQRS Retry candidate `4721ad86e5fe62ba14210d8d71a2ddc5d5cb972c` replaces the previous adapter fixture. Its [CI](https://github.com/componenta/cqrs-retry/actions/runs/48673737270) passed with 54 tests / 259 assertions, 100% statement coverage and 45/49 strict mutants (91.84%). Same-runner medians for prior adapter / candidate, ns/op: standard success 1892.1 / 1707.2 (-9.8%); explicit zero-delay success 2026.8 / 2078.4 (+2.5%); recover one 3387.6 / 3456.9 (+2.0%); recover two 4635.3 / 4771.3 (+2.9%); exhaustion 4745.4 / 4846.9 (+2.1%). The non-default overhead remains an open performance trade-off, not a proven across-the-board improvement.

The existing four explicit-policy topology traces retain their exact 4 ms delay, interrupted-wait and ownership assertions. Add eight default-policy dispatch traces: each middleware order with complete or interrupted waits executes two distinct operations on the same middleware and real lease manager. The default failure implements the actual retryable exception marker. Each run verifies the original operation and exact terminal result, three downstream attempts, documented 75–125 ms integer jitter bounds, exact remaining wait after interruption, the elapsed time and per-dispatch acquisition/release counts. The default fixture uses a 1000 ms TTL so the real lease covers both bounded delays without expiring. No cache internals, fixed random seed or endpoint occurrence is asserted. Both exact-source fixture matrices keep the existing stable dependency checks and quality thresholds. Acceptance requires a fresh CI result; no production change or release.
