# Payslip ZIP write and directory-race follow-up — team-sync-9bb

**Status:** in_progress (local verification passed; not merged)
**Bead:** team-sync-9bb
**Branch:** fix/team-sync-9bb-payslip-zip-writes
**Base:** origin/main @ 7a7c500521e9b22ffc70139d8445a93ea0c2d8b2

## Scope

- `team-sync-be/app/Services/Payroll/PayslipZipExportService.php` — reject short PDF temp writes; make shared/per-export directory creation race-safe, including PHP warning-to-exception handling.
- `team-sync-be/tests/Unit/Services/Payroll/PayslipZipExportServiceTest.php` — cover partial-write cleanup, successful mkdir race recovery, warning suppression, unrecovered directory failure, and existing cleanup behavior.
- No changes to the merged ZIP export architecture or unrelated domains.

## Verification

- Focused tests: `php artisan config:clear && ./vendor/bin/pest tests/Unit/Services/Payroll/PayslipZipExportServiceTest.php tests/Feature/Payroll/PayrollExportPdfTest.php` — 16 warning-status tests (82 assertions), all successful; warnings are the existing missing-`.env` reads.
- Full backend suite: `composer test` — 108 passed (9,671 assertions), 1,831 warnings from missing-`.env` reads; no failures.
- Pint `--test` passed for the touched PHP files; `git diff --check` clean.
- Runtime memory/large-concurrency measurement not performed. All payroll details remain eagerly loaded; temporary disk use scales with total export size.

## Results

- Follow-up branch `fix/team-sync-9bb-payslip-zip-writes` is based on `7a7c500521e9b22ffc70139d8445a93ea0c2d8b2`; not merged.
- Keep `team-sync-9bb` open until the follow-up is merged and post-merge checks pass.
