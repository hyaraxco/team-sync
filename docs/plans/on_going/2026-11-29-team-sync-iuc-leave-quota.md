# team-sync-iuc leave request entitlement boundary

Status: IN_PROGRESS — local focused and full backend gates pass; PR #169 checks pending.
Bead: team-sync-iuc

## Contract

Validate a leave request's entitlement before inserting its row. Preserve the existing transaction, exception behavior, and post-commit notification. The request at exactly the remaining quota must succeed; a request exceeding the quota must fail.

## Implementation

- Build an unpersisted `LeaveRequest` from the existing DTO and validate it before `LeaveRequest::create()` persists the request.
- Add an API-level regression covering a pending request that reaches the annual leave quota exactly.

## Verification

`php artisan config:clear --ansi` passed, followed by `php artisan test --filter=LeaveRequestQuotaValidationTest`: 8 tests passed (16 assertions). The focused run used the existing canonical checkout's `vendor/` through a temporary symlink, removed afterward. `php -l` passed for both changed PHP files. Branch was explicitly rebased onto current `origin/main` as a no-op at `3a375bac67676354e0c8ebcee820f8ce55b700c4`; no commits are ahead of main.
Full backend gate: `composer test` passed: 1,923 passed, 1 skipped, 9,558 assertions; duration 106.52s. This run cleared config first. The existing canonical checkout's `vendor/` was exposed through a temporary symlink and removed after the command.
PR: https://github.com/hyaraxco/team-sync/pull/169
Commit: `4d2ea5b969708f4a6795394a24d808576d5ff625` on `fix/team-sync-iuc-leave-quota`; parent `3a375bac67676354e0c8ebcee820f8ce55b700c4`. The commit contains only this plan, the repository fix and its quota regression test.
