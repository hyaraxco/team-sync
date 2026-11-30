# TEA-118: Serialize setup bootstrap

Status: COMPLETED (implementation and local acceptance verification; merge pending review)

## Scope

- Preserve completed-setup rejection and existing successful setup response.
- Reject simultaneous bootstrap attempts with HTTP 409 using a non-blocking 30-second cache lock.
- Re-check setup completion while holding the lock and release it on every exit.
- Cover contention and failure followed by successful retry in setup feature tests.
- No schema, dependency, frontend, or configuration changes.

## Verification

Run `cd team-sync-be && php artisan config:clear && ./vendor/bin/pest tests/Feature/Setup/SetupControllerTest.php`.

Result: 11 tests passed, 89 assertions, 1.29 seconds. Contention returns HTTP 409 without creating a user; an injected transaction failure permits a successful retry; successful setup releases its lock.

## Operational limits

Workers must share the cache lock store. The 30-second lease must outlast bootstrap execution. Tests use the configured in-process array cache and do not establish cross-host locking behavior.
