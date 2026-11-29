# TEA-82: Role-specific dashboard hierarchy

Status: COMPLETED

## Scope

Align HR `Statistics.vue` and employee `EmployeeStatistics.vue` metric hierarchy with the decisions each role needs to make. Review the manager dashboard first and preserve its team-pulse-first composition. Do not redesign the manager dashboard or broaden changes into other roles.

## Decisions

- HR: identify employees needing performance intervention first, then promotion candidates and attendance context; workforce totals remain visible but secondary. Keep company statistics and permission-gated actions.
- Employee: make personal attendance and task completion primary; retain hours, leave balance, projects, and permission-gated actions.
- Manager: Team Pulse is already the team-level follow-up surface; leave its layout and role-specific content unchanged.

## Implementation

Use compact responsive two-column metric groups on tablet/desktop, collapsing to one column on mobile. Give HR performance follow-up and employee attendance/leave distinct, permission-gated action areas. Preserve the employee’s office clock-in/out action, state-matched attendance permissions, remote-user exclusion, eight-hour checkout minimum, attendance refresh, success/error toast behavior, and all metric sources/values. Retain Manager Team Pulse ordering and team scope.

## Acceptance and verification

- HR/employee component tests: 16 passed before employee action extraction.
- Employee action and EmployeeStatistics suites: 32 passed across three suites; covered office clock-in/out, matched permissions, remote exclusion, eight-hour checkout, attendance refresh, and toast behavior.
- All directly affected dashboard component tests: 41 passed across four suites.
- Updated role/viewport E2E matrix passed 6/6. Employee checks assert leave visibility and no clock button for the seeded remote employee; office clock behavior is covered by component tests.
- Existing role dashboard smoke: 3 passed after the employee action extraction.
- Prettier, production build, and diff whitespace check passed after action extraction.
- Before/after screenshots exist for all three roles at desktop/mobile. Employee and Manager after screenshots were refreshed after action extraction; visual review found no clipping and preserved Manager Team Pulse first.
- Authenticated Playwright axe comparison against detached main found no new violation IDs/targets in changed dashboard areas. Existing sidebar, HR attendance-list, and Manager Team Pulse findings remain.
- The guard suite passed 9 files but failed 33 Header tests due to missing `localStorage`; detached main reproduced the same failure.
- PR #168 (`f9e4f299cac3a4e3584f2624a52ab85035a3b0fc`) passed FE Tests and GitGuardian checks, merged at `362c47136e6bf583245905e958cc07c58984c56d`, and post-merge FE Tests run `46222077663` succeeded; bead `team-sync-3pa` closed.
