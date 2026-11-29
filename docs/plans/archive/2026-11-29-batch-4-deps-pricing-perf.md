# Batch 4: Frontend Deps, Pricing/License UI, and Performance Query Batching

Status: COMPLETED
Branch: `feat/batch-4-deps-pricing-perf`
Tickets: `team-sync-2ps` (supersedes `team-sync-tfb`), `team-sync-5pe`, `team-sync-elv`

## Design Read (team-sync-5pe)

Reading this as: an Indonesian HRIS for employees and HR, Manager, Finance and Superadmin operators. Calm, structured enterprise workspace. ENERGY 2 / RHYTHM 2 / MOTION 1.

## Scope & Implementation

1. **team-sync-2ps (superseding team-sync-tfb) — Drop `lodash` from `team-sync-fe`:**
   - Added `src/utils/debounce.js` with `debounce(fn, wait)` + `.cancel()` and unit test `src/tests/utils/debounce.test.js`.
   - Replaced `lodash` `capitalize` and `startCase` in `src/utils/formatUtils.js` and `src/utils/attendanceUtils.js` with native helpers.
   - Replaced `import _ from "lodash"` (`_.capitalize`) with `capitalize` from `@/utils/formatUtils` in `staff-member/list/CardList.vue`, `team/detail/Header.vue`, `ProjectDetail.vue`, and `TeamDetail.vue`; removed unused `import _ from "lodash"` in `project/list/CardList.vue`.
   - Replaced `import { debounce } from "lodash"` with `@/utils/debounce` across 8 views and updated `MyOvertime.smoke.test.js`, `ProjectDetail.smoke.test.js`, and `ProjectDetail.squad-summary.smoke.test.js`.
   - Removed `lodash` from `package.json` and `bun.lock` (`bun remove lodash`).

2. **team-sync-5pe — Align `UpgradePlan.vue`, `Header.vue`, and `Sidebar.vue` with Team Sync design system:**
   - Removed nested `<main>` inside `Admin.vue` and duplicate outer page padding in `UpgradePlan.vue`; reused `MainCard` (wrapper mode), `StatusBadge`, `Alert`, `text-brand-dark`/`text-brand-light`, `border-brand-border`, and `tabular-nums`.
   - When `can("license-view")` is true, fetches and displays verified current license details (`setupStore.fetchCurrentLicense()`, treating HTTP 404 as empty license without error) with loading, error, and empty states; keeps non-purchase notice with zero purchase or plan-selection CTAs for all roles.
   - Aligned `Header.vue` `"admin.upgrade-plan"` title/subtitle (`License Management`) and replaced the `Sidebar.vue` `"Team Sync Pro / Multi-tenancy, SSO / Upgrade Now"` promo card with a calm `License & Terms` navigation link.

3. **team-sync-elv — Batch performance score inputs and avoid eager review loads on writes:**
   - Updated `PerformanceReviewRepository::updateCycle()` and `deleteCycle()` to query `PerformanceReviewCycle` (`findOrFail` / `withCount('reviews')`) without eager-loading `reviews` relations.
   - Batched template section weights, positive feedback counts, goals, attendance aggregates, and `staffMember.user` eager load in `getEmployeeScoresForCycle()`.
   - Added query-count tests in `TopsisCandidatePipelineTest.php` and `ReviewCycleGuardsTest.php`.

## Acceptance & Verification

- **BE:** `./vendor/bin/pint --test` passed on modified files; `php artisan config:clear && ./vendor/bin/pest tests/Feature/Performance/` passed **169/169 tests (707 assertions)**.
- **FE Lint & Build:** Targeted `eslint --max-warnings 0` passed on modified FE files (full `bun run lint` has 14 pre-existing issues in unrelated untouched files). `bun run build` succeeded cleanly after the final `setup.js` / `UpgradePlan.vue` edit.
- **FE Vitest:** After the final `setup.js` / `UpgradePlan.vue` edit, `setup.test.js`, `UpgradePlan.test.js`, and `Sidebar.smoke.test.js` passed **3/3 files (40/40 tests)**; the remaining 13 lodash-related suites passed earlier (16/16 suites, 132 tests before the final 404 empty-state edit). Full `bun run test` hits a pre-existing Node 26 `--localstorage-file` `localStorage` undefined failure in 5 unrelated shell/composable suites (`Header.smoke.test.js`, `Header.test.js`, `Admin.layout.test.js`, `useSidebar.test.js`, `useDarkMode.test.js`) documented on `main`.
- **Browser verification (`team-sync-5pe`):** Verified `vite preview` production build with mocked `/api/v1/me`, `/api/v1/licenses/current`, and `/api/v1/my-notifications` at desktop (`1280x800`) and mobile (`390x844`) in light and dark modes (`mainCount: 1`, zero horizontal overflow, zero console errors) prior to the final `setup.js` 404 empty-state edit. Live E2E Playwright (`bun run e2e`) against MySQL backend was not run.
