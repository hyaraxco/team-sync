# Stream payslip ZIP export, reduce peak memory — team-sync-9bb

**Status:** COMPLETED
**Bead:** team-sync-9bb
**Branch:** ghostex/reduce-payslip-zip-memory (isolated worktree; no merge)
**Base:** origin/main @ bd38440431c11f652fa6d8fc41aa182182ab8006

## Scope

- `team-sync-be/app/Http/Controllers/PayrollController.php` — thin `exportPdf()` orchestration + HTTP error mapping only.
- `team-sync-be/app/DTOs/Payroll/PayslipZipExportDto.php` — export path and download filename returned to the controller.
- `team-sync-be/app/Services/Payroll/PayslipZipExportService.php` — narrowly scoped service: archive generation, temp-file lifecycle/cleanup, partial-ZIP removal, payslip filename construction.
- `team-sync-be/tests/Feature/Payroll/PayrollExportPdfTest.php` — feature coverage (unchanged contract).
- `team-sync-be/tests/Unit/Services/Payroll/PayslipZipExportServiceTest.php` — focused service tests.
- No changes to `PayslipPdfService`, routes, response shape, permissions, `PayrollDetail`, or other layers.
- No changelog edit (scope-limited ticket).

## Layering (repo rule)

Controller (thin) → Service (logic) → Repository → Interface. `exportPdf()` no longer creates ZIPs, temp files, or names; it delegates to `PayslipZipExportService::buildPayslipZip()`, which returns a small `PayslipZipExportDto` for the HTTP download. No new repository needed: rendering already goes through `PayslipPdfService`, data through `PayrollQueryService::findByIdWithDetails`. No interface added (concrete service autowired, matching `PayslipPdfService` usage).

## Skills

- `ponytail` (full) — smallest complete change, reuse `PayslipPdfService`, no extra abstraction beyond one narrow service the layering rule requires.
- `antislop` — read; no UI work. Mode question unresolved (no `~/.config/antislop/settings.json`; not blocking non-UI backend work).
- Party mode skipped: single-layer change + tests.
- `~/.agents/main.md` requested by harness does not exist here; proceeded with repo `AGENTS.md` + `team-sync-be/AGENTS.md` + `docs/party-mode.md`.

## Problem

`exportPdf()` rendered every payslip to a PDF string and called `ZipArchive::addFromString()`. libzip buffers added strings in memory until `close()`, so peak memory grew with total PDF bytes. Cleanup/filename/archive logic also lived in the controller, violating thin-controller layering. Zip-open failure leaked a partial ZIP; no per-payslip temps existed.

## Approach (smallest change meeting acceptance + layering)

1. `PayslipZipExportService::buildPayslipZip(Payroll $payroll, string $exportDirectory): PayslipZipExportDto|false`; service owns month, output path and download filename construction.
2. Per payslip: `PayslipPdfService::render()` once, write PDF to per-export temp `.pdf` under `dirname(zipPath)/<uuid>-tmp/`, `unset`, `ZipArchive::addFile()`. Only one PDF string in memory at a time; libzip streams temps from disk at `close()`. `memory` peak = max single PDF + DomPDF internals, not sum.
3. `close()` before removing any temps, so successful entries are preserved. libzip reads temps at `close()`.
4. `finally`: remove every tracked temp + `rmdir` temp dir on success/failure; on failure silently close ZIP + `discardArchive()` partial ZIP. Temp-write (`writeTempFile`), `addFile`, `close`, render failures all cleaned. Returns `false` on ZIP-open failure; throws otherwise.
5. `discardArchive(string $zipPath)` service method for safe partial/final-ZIP removal (controller-safe, post-build failure).
6. Protected seams `createZip()` / `writeTempFile()` for focused tests (mocked `ZipArchive`, forced write throw) — no new runtime config.
7. Payslip entry filename = old `payslipFilename()` moved into service unchanged (`month_employeeCode_name_payslip_id.pdf`, ascii/slug, `staff-` fallback, `employee`, 60-char limit).
8. Controller error semantics preserved: `ModelNotFoundException`→404 `Payroll Not Found`; empty details→404; zip-open→500 `Unable to create payroll PDF archive`; `\Throwable`→500 `Internal Server Error` + `Log::error`, discard partial ZIP; `Unable...` not emitted for render/temp/add/close (those bubble to 500 generic, same as before); success: `detail_exported` activity log + `download(...Content-Type application/zip...)->deleteFileAfterSend(true)`; `deleteFileAfterSend` removes final ZIP; temps already removed. (`mkdir` output/temp dirs unchanged 0755 recursive.)

## Acceptance mapping

- Each generated PDF written to temporary storage + added without retaining all PDF contents: 2 + feature/service tests.
- Temp files + partial ZIP removed on success/failure; final ZIP removed after send: `finally` + `discardArchive` + `deleteFileAfterSend`.
- Successful archive entries preserved: close-before-cleanup ordering; feature asserts 2 valid `%PDF` entries; service asserts entries + contents.
- Test successful archive entries + cleanup on render failure: feature tests.
- Focused service coverage incl. cleanup on render/write/add/close failure: `PayslipZipExportServiceTest`.
- Thin controller + business logic in service; existing payroll service; no layering violation.

## Verification

- Latest-base focused tests: `php artisan config:clear && ./vendor/bin/pest tests/Unit/Services/Payroll/PayslipZipExportServiceTest.php tests/Feature/Payroll/PayrollExportPdfTest.php` — 12 warning-status tests (61 assertions), all successful; warnings are caused by missing `.env` file reads.
- Latest-base full backend tests: `composer test` — 108 passed (9,634 assertions), 1,825 warning-status tests caused by missing `.env` file reads; no failures.
- Laravel Pint `--test` passed on controller, service, DTO, and unit test. `git diff --check` clean.
- PHP syntax checks passed for controller, service, and DTO.
- Skills `ponytail` + `antislop` read; Party mode not used; no UI. Peak memory reduction is structural, **not runtime-measured**.

## Results

- PR #171 and follow-up PR #173 are merged. Final merge SHA: `3b08f28617210fd0019b49e301257aebb4f0ac87`.
- PR-head BE Tests passed on `1a2ff7c` (run `46223708582`) and `b6fb0dc` (run `46225426233`); post-merge BE Tests passed on `3b08f28` (run `46225627835`).
- Follow-up focused suites passed (16 warning-status tests, 82 assertions); `composer test` passed (108 passed, 9,671 assertions; 1,831 missing-`.env` warnings). Pint and `git diff --check` passed.
