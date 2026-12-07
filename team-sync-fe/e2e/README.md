# E2E Test Suite — Team Sync

## Overview

End-to-end tests using **Playwright** against the Team Sync fullstack application (Vue 3 frontend + Laravel 12 backend).

Tests run sequentially (1 worker) because they share a seeded backend database.

Only regression specs belong in this suite. Temporary log-only debug specs
were removed during cleanup; do not commit page/API dumps as passing tests.

## Prerequisites

- Node.js `^20.19.0 || >=22.12.0` (see `package.json`; `.nvmrc` selects the local version)
- Bun package manager
- Docker with a local Unix socket and free loopback ports `8002` (backend) and `4173` (frontend)
- Seeded E2E role accounts for Staff, Manager, HR, Finance and Superadmin

## Setup

Run commands from `team-sync-fe/`. Preparation accepts only the checked-in E2E Compose file with its pinned hash. It uses the `teamsync-e2e-reset` project and Compose-managed project-scoped volumes, test-only database credentials, and a read-only `/dev/null` mount over backend `.env`. The primary stack retains its existing external `teamsync-e2e-isolated_e2e-*` volumes. Preparation does not read the development `.env` or use the default Compose project. `migrate:fresh` resets only the E2E database. Confirm `127.0.0.1:8002` is free before normal E2E use. The guard checks do not start Docker or reset databases.

Install dependencies and the browser without touching the backend database:

```bash
bun install
bun run e2e:install
```

With Node and PHP 8.2 or newer installed, run `bash ../team-sync-be/scripts/e2e-prepare-be-guard-test.sh` to check target refusal and reset ordering with fake Docker. It does not start Docker or run seeds.

## Running Tests

`bun run e2e` runs backend preparation and resets the approved E2E database before Playwright. Use only its pinned Compose target; do not override `E2E_BE_DIR` or the Compose file to point at a development or production stack. The guard acceptance test is `bash ../team-sync-be/scripts/e2e-prepare-be-guard-test.sh`. This documented command can start/reset the disposable E2E stack; it was not run for this review.

For destructive role coverage without MySQL, provision the guarded SQLite sandbox's local toolchain image as documented in [`../../scripts/sandbox/README.md`](../../scripts/sandbox/README.md), then run from the repository root:

```sh
sh scripts/sandbox/run.sh team-sync-tea13-toolchain:local --phase roles --seconds 1800
```

`bun run e2e:ui` and the default Playwright config skip preparation. They require the approved, already-seeded Compose backend on `8002`. Both start their own Vite server on `4173` and refuse to reuse any existing frontend. Stop a separate frontend on that port before starting normal E2E. The sandbox owns separate loopback servers and uses only its guarded SQLite backend on `8000`.

## Role fixtures and matrix

Source-backed permissions and endpoint boundaries are tracked in [the RBAC route and API source inventory](./rbac-feature-matrix.md). Its allow/deny cells reflect source permissions, not verified runtime behavior; API authorization remains unverified where route declarations provide no explicit boundary. Unverified outcomes are not behavior-test evidence. A hidden link or frontend redirect does not prove that the backend denies access.

TEA-63 behavior specs use five separate employee accounts and real API responses: `role-shell-behavior.spec.ts` (profile persistence, notifications, dashboards, analytics and licenses), `role-workforce-behavior.spec.ts` (workforce/team and attendance workflows), `role-performance-behavior.spec.ts` (performance ownership and administration), and `role-finance-project-behavior.spec.ts` (payroll/THR authority, payslip ownership and project membership). Test titles identify the role; retained failure screenshots and traces remain inside the disposable sandbox and are deleted with it. The bounded JUnit summary is retained by the host runner, not raw sensitive browser artifacts.

The sandbox role phase runs the changed behavior specs first, then the complete role suite: navigation/button matrix, payroll, attendance/cuti bersama, meetings, project lifecycle, THR, performance templates/outcome rules/reviewer overrides, and the behavior specs. It records focused and complete JUnit summaries separately and returns failure if either run fails. Each invocation receives a fresh guarded SQLite fixture with separate Engineering and Operations teams, a shared project, review rating sections, and a historical paid Staff payslip. These synthetic fixtures are not payroll calculation evidence. Cross-role actors never reuse the same browser context. The legacy project capability benchmark assumes obsolete HR payroll authority and is excluded from both this suite and the matrix evidence.

Source-only or unexecuted cells remain **unverified**. A linked test describes its assertions; only recorded successful execution establishes runtime coverage.

## Current normal-fixture accounts

Each listed account belongs to the normal E2E seed. Passwords are local test values and must not be reused in production.

| RBAC role | Employee account |
|---|---|
| Staff | `agung@teamsync.com` |
| Manager | `yudhis@teamsync.com` |
| HR | `tasyia@teamsync.com` |
| Finance | `dwimeta@teamsync.com` |
| Superadmin | `superadmin@teamsync.com` |

The Superadmin account comes from `E2ESuperadminSeeder` (`database/seeders/E2E/`), an E2E-only fixture that runs after `RolePermissionSeeder` and is called by both `MinimalPayrollE2ESeeder` (normal E2E setup) and `SandboxRoleSeeder` (guarded SQLite sandbox). It holds employee profile `SUP001` and explicitly assigns only the `superadmin` RBAC role. It is not registered in `DatabaseSeeder`, `DemoDataSeeder` or any production/demo path, and the 11 `MobileDevelopmentDummySeeder` accounts stay Staff-only.

The guarded SQLite sandbox (`scripts/sandbox/run.sh <image> --phase roles`) builds the same five accounts from scratch in `/scratch` and refuses non-empty or non-scratch databases. Its database reset lives behind that guard; normal E2E setup uses the pinned `teamsync-e2e-reset` Compose target at port `8002`.

### Environment variables

| Variable | Default | Description |
|----------|---------|-------------|
| `E2E_FE_BASE_URL` | `http://127.0.0.1:4173` | Frontend URL |
| `VITE_API_BASE_URL` | `http://127.0.0.1:8002/api/v1` | Backend API URL |
| `E2E_SUPERADMIN_EMAIL` | `superadmin@teamsync.com` | Superadmin E2E fixture login |
| `CI` | (unset) | Set in CI to enable retries |

## Architecture

e2e/
├── *.spec.ts              # Test spec files
├── global-setup.ts        # Verify backend ownership and health
├── helpers/
│   ├── auth.ts            # Role-based login helper
│   ├── backend.ts         # Queue processing helpers
│   └── evidence.ts        # Screenshot capture helper
├── support/
│   ├── fixtures/
│   │   └── index.ts       # Extended test fixtures (authenticatedPage, userFactory, loginAs)
│   ├── factories/
│   │   └── user.factory.ts # User data factory with auto-cleanup
└── README.md              # This file
```

### Fixtures

The fixture architecture extends Playwright's `test.extend()` to provide:

- **`authenticatedPage`** — A page pre-logged-in as HR (most common E2E actor)
- **`userFactory`** — Factory for building test user payloads with auto-cleanup
- **`loginAs`** — Helper to login as any role on the current page

```typescript
import { test, expect } from '../support/fixtures';

test('HR can view staff list', async ({ authenticatedPage }) => {
    const { page } = authenticatedPage;
    await page.goto('/admin/staff-members');
    await expect(page.getByText('Staff Members')).toBeVisible();
});
```

### Factories

Factories build deterministic test data payloads:

```typescript
import { test } from '../support/fixtures';

test('create user flow', async ({ userFactory, page }) => {
    const payload = userFactory.buildUserPayload({ name: 'Jane Doe' });
    // Use payload in form fills or API calls
});
```

### Helpers

- **`auth.ts`** — `loginAsRole(page, role)` handles the seeded roles listed above.
- **`backend.ts`**: `drainQueue()` for processing queued jobs during E2E
- **`evidence.ts`** — `captureEvidence(page, filename)` for full-page screenshots

`drainQueue()` requires the approved, running Compose `web` container. It fails if the container is unavailable and never falls back to host PHP. The SQLite sandbox uses only its guarded scratch queue adapter. Payroll generation checks require an observed `POST /payrolls/generate`; a disabled submit button must have an explicit readiness denial.

## Best Practices

1. **Selectors**: Use `data-testid` attributes, `getByRole()`, `getByText()`, or `getByLabel()` — never CSS class selectors
2. **Isolation**: Each test should be independent. Don't rely on test execution order
3. **No hard waits**: Use `expect().toBeVisible()`, `waitForURL()`, or `waitForResponse()` — never `page.waitForTimeout()`
4. **Login once per test**: Use the `authenticatedPage` fixture or `loginAs` helper
5. **Evidence on failure**: Playwright auto-captures screenshots and traces on failure (configured in `playwright.config.ts`)

## CI Integration

- FE CI runs Vitest, production build and the configured accessibility audit. It does not run Playwright role E2E.
- Playwright writes JUnit output; the local config retains traces, screenshots and video on failure.

## Troubleshooting

- **"Backend health endpoint is not ready"**: Check that the approved stack is running on `8002`. To recreate its disposable fixtures, use `bun run e2e:prepare:be`. If the port is occupied, free it before trying again; do not start a development backend or change the API URL.
- **"Seeded login for role X is unavailable"**: Check which lane is running. Normal preparation seeds the disposable Compose database. In the guarded SQLite lane, rerun the roles sandbox instead of invoking normal preparation.
- **Flaky timeout on login** — Increase `timeout` in `loginAsRole` or check backend response time
- **"Cannot find module"** — Run `bun install` and `bun run e2e:install`
