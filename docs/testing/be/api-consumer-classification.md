# API consumer classification (route inventory without an active Vue consumer)

Planning document for `team-sync-q07.8`. No API was removed, changed, or deprecated by this work. All dispositions are proposals with preconditions.

## Scope and method

| Step | Source | Result |
|---|---|---|
| Route inventory | `php artisan route:list --json` on `main` at `b8ae5b9` | 276 routes under `/api/v1` |
| Vue callers | `axiosInstance.<verb>(<literal or template>)` in `team-sync-fe/src/stores/` and `team-sync-fe/src/views/`, plus components that dispatch store actions | 218 routes matched by a live call |
| Store actions | Every `async <name>()` block in `team-sync-fe/src/stores/*.js`, body scanned for its `axiosInstance` call | 282 action-to-call sites; 54 actions no view/component dispatches |
| Backend/test evidence | `rg` over `team-sync-be/tests/` | Test-only consumers identified |
| E2E evidence | `rg` over `team-sync-fe/e2e/` | E2E-only consumers identified |

58 of 276 routes have no live Vue call. Of those, 46 are reachable only through a store action that no view or component dispatches; the remaining 12 have no Vue call at all.

### Scan limitations

- Paths are matched after normalising `${expr}` and `{param}` to `{x}`. A call built from a concatenation or a runtime value that does not start with a literal is invisible to this scan.
- One dynamic endpoint exists and was resolved by hand: `stores/auth.js:221` selects `/email/verify/send` or `/email/verification-notification` from `this.token`.
- Laravel form-method spoofing is honoured: a `POST` call carrying `_method: "PUT"` (body field or `FormData` entry) satisfies the matching `PUT` route.
- No mobile or third-party client exists in this repository. The LP3ES mobile app appears only as seeded project data (`database/seeders/MobileDevelopmentDummySeeder.php`), not as a client. Any consumer outside this repository is unverifiable from source and is therefore never recorded as confirmed.
- E2E specs run against a disposable backend; their direct `page.request` calls are real HTTP consumers, but they are test traffic, not product traffic.

## Disposition rules used below

| Disposition | Meaning |
|---|---|
| `keep` | A current consumer exists outside the dead store action: live Vue path, signed link, backend feature test, or E2E spec. Removing it needs a replacement decision. |
| `wire` | The endpoint and its backend test are intentional, but no Vue surface reaches it. The fix is UI wiring or deleting the unused store action, not deleting the route. |
| `deprecate` | No consumer and no plausible product use. Not applied to any route in this ticket. |
| `needs validation` | No confirmed consumer of any kind; product/API owner must confirm before any change. |

## Candidate routes (58)

Middleware shown is the effective chain after the `api`, `auth:sanctum`, and `throttle:api` group.

### Enhanced analytics endpoints behind dead store actions

| Method | Path | Middleware | Current evidence | Disposition | Removal preconditions |
|---|---|---|---|---|---|
| GET | `/analytics/workforce/turnover-rate` | `perm:analytics-hr-view` | `stores/analytics.js:226` action `fetchTurnoverRate` never dispatched; no backend test | needs validation | Product confirms the metric is unused; no client inventory lists it |
| GET | `/analytics/workforce/average-tenure` | `perm:analytics-hr-view` | `analytics.js:240`; `AnalyticsEndpointGapTest` | wire | Either wire the Workforce tab or delete the action |
| GET | `/analytics/workforce/new-hire-trends` | `perm:analytics-hr-view` | `analytics.js:254`; no backend test | needs validation | As above |
| GET | `/analytics/workforce/demographics` | `perm:analytics-hr-view` | `analytics.js:442`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/attendance/compliance-rate` | `perm:analytics-hr-view` | `analytics.js:269`; no backend test | needs validation | As above |
| GET | `/analytics/attendance/patterns` | `perm:analytics-hr-view` | `analytics.js:283`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/attendance/remote-office-ratio` | `perm:analytics-hr-view` | `analytics.js:297`; no backend test | needs validation | As above |
| GET | `/analytics/attendance/correction-frequency` | `perm:analytics-hr-view` | `analytics.js:456`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/leave/utilization-rate` | `perm:analytics-hr-view` | `analytics.js:312`; no backend test | needs validation | As above |
| GET | `/analytics/leave/balance-trends` | `perm:analytics-hr-view` | `analytics.js:326`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/leave/peak-periods` | `perm:analytics-hr-view` | `analytics.js:340`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/leave/approval-turnaround` | `perm:analytics-hr-view` | `analytics.js:470`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/leave/type-distribution` | `perm:analytics-hr-view` | `analytics.js:484`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/payroll/cost-per-employee` | `perm:analytics-finance-view` | `analytics.js:498`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/payroll/processing-time` | `perm:analytics-finance-view` | `analytics.js:512`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/projects/timeline-adherence` | `perm:analytics-project-view` | `analytics.js:398`; `AnalyticsEndpointGapTest` | wire | As above |
| GET | `/analytics/projects/task-velocity` | `perm:analytics-project-view` | `analytics.js:412`; no backend test | needs validation | As above |
| GET | `/analytics/projects/overdue-trends` | `perm:analytics-project-view` | `analytics.js:426`; no backend test | needs validation | As above |
| GET | `/analytics/project/resource-utilization` | `perm:analytics-project-view` | `analytics.js:526`; `AnalyticsEndpointGapTest` | wire | As above |

The five performance analytics actions (`fetchTeamPerformanceSummary`, `fetchCompanyPerformanceSummary`, `fetchRatingDistribution`, `fetchGoalCompletionRate`, `fetchFeedbackMetrics`) are also dead, but `fetchPerformanceAnalytics` calls the same five URLs and is dispatched by `views/admin/analytics/AnalyticsDashboard.vue:226`, so those routes are live Vue and are not candidates.

### Reference options behind dead store actions

| Method | Path | Middleware | Current evidence | Disposition | Removal preconditions |
|---|---|---|---|---|---|
| GET | `/options/religions` | `auth:sanctum` | `option.js:90`; `OptionControllerTest` | keep | Backend/test-only reference data; no FE surface reads it |
| GET | `/options/marital-statuses` | `auth:sanctum` | `option.js:103`; `OptionControllerTest` | keep | As above |
| GET | `/options/blood-types` | `auth:sanctum` | `option.js:116`; `OptionControllerTest` | keep | As above |
| GET | `/options/ptkp-statuses` | `auth:sanctum` | `option.js:129`; `OptionControllerTest` | keep | As above |
| GET | `/options/task-priorities` | `auth:sanctum` | `option.js:155`; `OptionControllerTest` | keep | As above |
| GET | `/options/task-statuses` | `auth:sanctum` | `option.js:168`; `OptionControllerTest` | keep | As above |
| GET | `/options/skill-levels` | `auth:sanctum` | `option.js:181`; `OptionControllerTest` | keep | As above |

`Step2JobInfo.vue` fetches employment types, job statuses, and work locations only; it renders PTKP from a static list, which is why `fetchPtkpStatuses` is unreachable.

### Profile-scoped reads behind dead store actions

| Method | Path | Middleware | Current evidence | Disposition | Removal preconditions |
|---|---|---|---|---|---|
| GET | `/my-hybrid-overrides` | `auth:sanctum` | `hybridSchedule.js:81`; `MyHybridOverridesTest` | keep | Backend/test-only; FE uses `fetchMyHybridSchedule` only |
| GET | `/attendances` | `perm:attendance-list` | `attendance.js:189` (`fetchTodayAttendances`); many backend tests | keep | Admin list uses `/attendances/all/paginated` |
| GET | `/attendances/{attendance}` | `perm:attendance-list` | `attendance.js:256`; `AttendanceFilterTest` etc. | keep | Detail is rendered from list rows today |
| GET | `/attendances/employee/{id}/statistics` | `perm:attendance-list` | `attendance.js:235`; `EmployeeAttendanceStatisticsTest` | keep | Used by `EmployeeStatistics.vue` through dashboard, not this action |
| GET | `/attendance-corrections/{id}` | `perm:attendance-correction-list` | `attendanceCorrection.js:107`; `AttendanceCorrectionControllerTest` | keep | Detail rendered from list rows |
| GET | `/holiday-calendars/{holiday_calendar}` | `perm:attendance-menu` | `holidayCalendar.js:97`; `HolidayCalendarTest` | keep | Edit form reuses list row |
| GET | `/meetings/{meeting}` | `perm:meeting-list` | `meeting.js:68`; `MeetingEndpointTest` | keep | Detail modal uses the list row |
| GET | `/overtime/{id}` | `perm:overtime-list` | `overtime.js:126`; `OvertimeControllerTest` | keep | Detail uses the list row |
| GET | `/project-tasks/{project_task}` | `perm:task-list` | `task.js:189`; `ProjectPaginationTest`, `project-task-lifecycle.spec.ts` | keep | Task detail modal uses `updateTask` response |
| GET | `/project-tasks/all/paginated` | `perm:task-list` | `task.js:201`; `ProjectPaginationTest` | keep | Task board uses `?project_id=` on the index |
| GET | `/thr/{id}` | `perm:thr-list` | `thr.js:33`; `ThrControllerTest`, `role-finance-project-behavior.spec.ts` | keep | THR table uses the list payload |
| GET | `/thr/{id}/details` | `perm:thr-list` | `thr.js:48`; `ThrControllerTest` | keep | Detail panel uses the list payload |
| GET | `/performance/feedback/{id}` | `perm:performance-menu` | `performanceFeedback.js:86`; `PerformanceReadEndpointTest` | keep | Feedback detail uses the list row |
| GET | `/performance/outcome-rules/{outcome_rule}` | `perm:review-cycle-manage` | `performanceReview.js:395`; `OutcomeRuleControllerTest`, `performance-outcome-rules.spec.ts` | keep | E2E reads a single rule |
| GET | `/performance/templates/{template}` | `perm:review-cycle-manage` | `performanceReview.js:460`; `PerformanceReviewTemplateControllerTest` | keep | Template edit reuses the list row |
| PUT | `/performance/cycles/{cycle}` | `perm:review-cycle-manage` | `performanceReview.js:115` (`updateCycle`) dead, but E2E `role-performance-behavior.spec.ts` and `performance-reviewer-override.spec.ts` call it | keep | Store action is the dead part, not the route |

### Payroll endpoints behind dead store actions

| Method | Path | Middleware | Current evidence | Disposition | Removal preconditions |
|---|---|---|---|---|---|
| GET | `/payrolls` | `perm:payroll-list` | `payroll.js:116` (`fetchPayrollsIndex`); ~20 backend payroll tests | keep | FE list uses `/payrolls/all/paginated` |
| GET | `/payroll-settings/bpjs-validation` | `perm:payroll-statistics` | `payroll.js:131`; `BpjsValidationTest` | keep | Settings page calls the same URL through a different action |
| GET | `/payroll-settings/versions/{id}/diff` | `perm:payroll-statistics` | `payroll.js:594`; `PayrollSettingVersionDiffTest` | keep | Diff modal not implemented in FE |
| PUT | `/payroll-details/{id}` | `perm:payroll-edit` | `payroll.js:295`; `PayrollDetailUpdateTest`, `PayrollAuthorizationTest` | keep | Inline detail edit not implemented in FE |

### Routes with no Vue call at all (12)

| Method | Path | Middleware | Current evidence | Disposition | Removal preconditions |
|---|---|---|---|---|---|
| GET | `/projects/{id}/tasks` | `EnsureProjectMembership`, `perm:task-list` | No store call. Direct E2E: `e2e/project-task-lifecycle.spec.ts:266,332,356`, `e2e/role-finance-project-behavior.spec.ts:162`; matrix note in `e2e/rbac-feature-matrix.md:52` | needs validation | See dedicated section; track in `team-sync-q07.22` |
| POST | `/staff-members/{id}/accept-nik-taxpayer` | `perm:payroll-process` | No FE call, no backend test | needs validation | Track in `team-sync-q07.23`; confirm the Finance UI intends to use it before removing |
| GET | `/email/verify/{id}/{hash}` | signed URL, no auth | `PasswordResetAndEmailVerificationTest::test_signed_verification_link_marks_email_as_verified`; FE result page `views/auth/VerifyEmailResult.vue` | keep | Signed-link consumer; removal would break verification mail |
| POST | `/email/verification-notification` | `throttle:60,1` | `stores/auth.js:221` selects it when no token; action `sendVerificationEmail` is currently undispached; backend tests | keep | Same flow as the signed link |
| POST | `/email/verify/send` | `throttle:60,1` | `stores/auth.js:221` selects it when a token exists; backend tests | keep | As above |
| PUT | `/me` | `auth:sanctum` | Reached via `POST /me` + `_method: PUT` (`stores/auth.js:170`); `MeEndpointTest` | keep | Form-method spoofing; profile edit is live |
| PUT | `/projects/{project}` | `perm:project-edit` | Reached via `POST /projects/{id}` + `_method: PUT` (`stores/project.js:136`) | keep | Multipart upload requires the spoofed form |
| PUT | `/staff-members/{staff_member}` | `perm:staff-member-edit` | Reached via `POST /staff-members/{id}` + `_method: PUT` (`stores/staffMember.js:118`) | keep | As above |
| PUT | `/teams/{team}` | `perm:team-edit` | Reached via `POST /teams/{id}` + `_method: PUT` (`stores/team.js:26` via `buildTeamFormData`) | keep | As above |
| PUT | `/project-tasks/{project_task}` | `perm:task-list` | Reached via `POST /project-tasks/{id}` + `_method: PUT` (`stores/task.js:57,98`); task board drag/drop and detail modal | keep | As above |
| GET | `/leave-requests` | `perm:leave-request-list` | Backend tests (`ProjectCapabilityBenchmarkTest:366` etc.); E2E navigates to `/admin/leave-requests`, which loads `/leave-requests/all/paginated` | keep | Index is the apiResource default; the paginated variant is the product path |
| GET | `/meetings` | `perm:meeting-list` | Backend tests (`MeetingEndpointTest:42`, `StaffScopeSecurityTest`); E2E navigates to `/admin/meetings`, which loads `/meetings/all/paginated` | keep | As above |

## `GET /projects/{id}/tasks` — exact evidence

**Route declaration** — `team-sync-be/routes/api.php:205-207`:

```php
// Project Tasks by project (membership-guarded)
Route::get('projects/{id}/tasks', [ProjectTaskController::class, 'getByProject'])
    ->middleware(EnsureProjectMembership::class);
```

**Effective middleware** (from `php artisan route:list`):

```
api, auth:sanctum, throttle:api,
App\Http\Middleware\EnsureProjectMembership,
Spatie\Permission\Middleware\PermissionMiddleware:task-list
```

`task-list` is attached by the controller itself, not the route: `ProjectTaskController::middleware()` (`app/Http/Controllers/ProjectTaskController.php:40-54`) returns `PermissionMiddleware::using(['task-list'])` for `index`, `getAllPaginated`, `getByProject`, `show`, comments, attachments, status logs, and writes.

**Handler** — `ProjectTaskController::getByProject(Request $request, int $projectId)` at `app/Http/Controllers/ProjectTaskController.php:101`:

```php
$tasks = $this->projectTaskRepository->getByProjectId($projectId);
return ResponseHelper::jsonResponse(true, 'Project Tasks Retrieved Successfully',
    ProjectTaskResource::collection($tasks), 200);
```

`ProjectTaskRepository::getByProjectId()` (`app/Repositories/ProjectTaskRepository.php:83-91`) loads `project.teams` and `assignee.user`, filters by `project_id`, then applies `applyCurrentUserReadScope()`. That scope only narrows for a user whose sole role is `staff`; a profileless staff user gets `whereRaw('1 = 0')`, and every other role is unfiltered.

**Membership check** — `app/Http/Middleware/EnsureProjectMembership.php`:

- No authenticated user → 401.
- `manager`, `hr`, or `superadmin` → bypass, `$next($request)`.
- Project id read from `route('project')` then `route('id')`; missing → 400.
- Project absent → 404.
- `ProjectMembershipService::isMember()` false → 403. `isMember()` returns false when the user has no `StaffMemberProfile`, so profileless non-privileged roles cannot pass membership.

**Runtime probe** (disposable SQLite `:memory:`, one seeded project with one team):

| Actor | `GET /projects/{id}/tasks` | Reason |
|---|---|---|
| profileless `superadmin` | 200, task list returned | role bypass in `EnsureProjectMembership` |
| `staff` on the project team | 200 | `isMember()` true |
| `staff` on another team | 403 | `isMember()` false |

**Correction to the earlier matrix.** The nested GET *is* membership-guarded, but only for non-privileged roles. `manager`, `hr`, and `superadmin` skip `EnsureProjectMembership` and are then gated by `task-list` alone. The row is therefore accurate only when stated as "membership-guarded except for manager/hr/superadmin". Authorization is unchanged by this ticket, and the disposition stays `needs validation` because the external client question (`team-sync-q07.22`) is unresolved.

## Unused store actions (46 routes, 54 action sites)

The 46 rows above marked `keep` or `wire` are reachable only through an action no view dispatches. These are cleanup candidates, not route candidates; deleting an action must not be treated as deleting an API.

| Store | Dead actions |
|---|---|
| `analytics.js` | 19 enhanced-metric actions plus the 5 performance ones (the 5 URLs are still reached by `fetchPerformanceAnalytics`) |
| `attendance.js` | `fetchMyAttendanceStatistics`, `fetchTodayAttendances`, `fetchEmployeeAttendanceStatistics`, `fetchAttendance` |
| `attendancePeriod.js` | `updatePeriod` (`lockPeriod` covers the live PUT) |
| `project.js` | `fetchProjectById` (duplicate of live `fetchProject`) |
| `task.js` | `fetchTask`, `fetchTasksPaginated` |
| `payroll.js` | `fetchPayrollsIndex`, `fetchBpjsValidation`, `updatePayrollDetail`, `fetchSettingVersionDiff` |
| `performanceReview.js` | `updateCycle`, `fetchOutcomeRule`, `fetchTemplateById` |
| `performanceFeedback.js` | `fetchFeedbackById` |
| `meeting.js` | `fetchMeeting` |
| `holidayCalendar.js` | `fetchHoliday` |
| `attendanceCorrection.js` | `fetchCorrection` |
| `hybridSchedule.js` | `fetchMyOverrides` |
| `overtime.js` | `fetchOvertimeDetail` |
| `option.js` | `fetchReligions`, `fetchMaritalStatuses`, `fetchBloodTypes`, `fetchPtkpStatuses`, `fetchTaskPriorities`, `fetchTaskStatuses`, `fetchSkillLevels` |
| `thr.js` | `fetchThrPayroll`, `fetchThrDetails` |
| `auth.js` | `sendVerificationEmail` |

## External and mobile clients

- No mobile client, SDK, or generated client lives in this repository. The only mobile artifact is seeded project data (`MobileDevelopmentDummySeeder`), which is not a consumer.
- `POST /staff-members/{id}/accept-nik-taxpayer` and `GET /projects/{id}/tasks` are the two routes with no in-repo consumer at all beyond E2E. A mobile build could legitimately call either, so neither is proposed for removal.
- Consumer inventories for clients outside this repository are not obtainable from source; the two `needs validation` routes above stay that way until the API owner records them.

## What this ticket did not do

- No route, middleware, controller, policy, store, or view was modified.
- No deprecation was declared. `deprecate` appears in the rules table only.
- No telemetry or runtime traffic analysis was performed; classification rests on source, tests, and E2E specs.
