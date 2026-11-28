# team-sync-d77 (TEA-94): Domain-by-Domain Feature Screen & RBAC Alignment Plan

Status: COMPLETED
Branch: `feat/team-sync-d77-performance` (Domain 1; subsequent domains proceed in domain-sized changes)
Baseline inventory: `team-sync-fe/e2e/rbac-feature-matrix.md`
Canonical visual/a11y reference: `team-sync-fe/docs/design-system.md`

## Scope & Rules

- Align feature screens domain-by-domain to `team-sync-fe/docs/design-system.md` without flattening RBAC workflows or inferring access from `job_title`.
- Keep real data, existing permissions, and working actions. Remove inert controls, decorative/unsupported metrics, and broken CSS/a11y patterns.
- Preserve `Dashboard.vue` role hierarchy redesign for `team-sync-3pa` (blocked by this ticket).

## Role Scope Baseline (from `rbac-feature-matrix.md` & `RolePermissionSeeder`)

| Role | Scope | Key Permission Boundaries |
| --- | --- | --- |
| Staff | Self-service only | Own attendance/leave/overtime/payslips, own profile/team view, assigned project tasks (`task-edit`), own reviews/goals/feedback (`performance-menu`, `review-self-submit`, `goal-create-own`). |
| Manager | Team/project scoped | `team-*`, `project-*` CRUD, `task-list` (delegates task creation/edit to PL/staff), `attendance-menu` + `attendance-correction-approve` + `leave-request-approve` + `overtime-approve`, `review-manager-submit`, `goal-assign-team`, `feedback-give`, `analytics-team-view`/`performance`/`project`. No `staff-member-list`, no `settings-hr-manage`, no `review-cycle-manage`, no `payroll-*`. |
| HR | Workforce, attendance, leave, performance, meetings | `staff-member-*`, `team-*`, `attendance-*`, `leave-request-*`, `overtime-*`, `settings-hr-manage`, `meeting-create`, `review-cycle-manage`, `review-calibrate`, `review-assign-reviewer`, `goal-assign-team`, `feedback-give`, read-only `payroll-readiness-view` & `thr-list`. No `project-create/edit/delete`, no `review-manager-submit`, no payroll mutations. |
| Finance | Payroll & THR owner | `payroll-*` CRUD/process, `thr-list/generate/approve/process`, `settings-finance-manage`, `analytics-finance-view`, read-only `overtime-list`, staff-level projects/self-service. |
| Superadmin | System-wide | All permissions including role assignment (`Step2JobInfo`) and system settings. |

## Domain Execution Order

### Domain 1: Performance (Current Slice — `feat/team-sync-d77-performance`)
Verified findings to fix:
1. **`GiveFeedback.vue` Manager RBAC fix**: Manager has `feedback-give` and `team-view`, NOT `staff-member-list`. Calling `staffMemberStore.fetchStaffMembers()` returns 403 for Manager. Load `staffMembers` when `can('staff-member-list')`, else load `fetchMyTeamMembers()` when `can('team-view')` and normalize recipients cleanly (and handle fetch errors without fake empty state).
2. **Feedback cross-navigation & RBAC**: `Sidebar.vue` only links `Feedback -> Received`. Add role-gated navigation on `FeedbackReceived.vue`, `FeedbackGiven.vue`, and `GiveFeedback.vue` (`Feedback Given` and `Give Feedback` visible only when `can('feedback-give')`).
3. **`ReviewDetail.vue` broken tokens, decorative purple & role tabs**:
   - Fix invalid `bg-[var(--color-surface-raised)]0` classes on lines 1176, 1342, 1381 to `bg-brand-primary`.
   - Replace decorative purple calibration banner/badge (`bg-purple-*`) with canonical cobalt/info theme styling.
   - Gate `Calibration` tab visibility/access to `can('review-calibrate') || reviewStatus === 'completed'` and `Manager Assessment` tab appropriately while keeping existing completed read-only views intact.
4. **Keyboard accessibility & design-system token cleanup across Performance views**:
   - Replace clickable `<MainCard @click>` / `<tr @click>` patterns (`MyGoals.vue`, `TeamGoals.vue`, `ReviewCycleList.vue`, `PendingCalibration.vue`, `MyReviews.vue`, `TeamReviews.vue`) with semantic links/buttons or keyboard-operable actions; add Escape/outside-click handling on `MyGoals.vue` action menu.
   - Gate `GeneratedReviewsList.vue` reviewer override button with `can('review-assign-reviewer')` and use `motion-safe:animate-pulse` on active generation icon.
   - Align dark-mode/contrast classes (`bg-gray-100`/`border-gray-200`/`text-gray-400` in rating boxes & skeletons) and clear loading/error/empty states.
5. **Tests & Rendered Verification**:
   - Update/add focused Vitest specs for `GiveFeedback` (HR vs Manager recipient loading + error state), `FeedbackReceived` / `FeedbackGiven` RBAC links, `ReviewDetail` rating classes & calibration tab gating, and `TeamGoals`/`MyGoals` keyboard action links.
   - Run `vitest`, `bun run build`, and headless Chromium rendered verification (light + dark mode, mobile 390px, tablet 768px, desktop 1280px).

### Domain 2: Attendance, Leave, Overtime, Hybrid & Holidays
Verified findings to address next:
- `AttendancePeriods.vue`: remove inert `Review` button (or wire to readiness/mismatches), gate `Create Period` / `Lock Period` (`settings-hr-manage` or HR-only write check vs Manager `attendance-menu` read) and gate `Generate Payroll` with `can('payroll-create')`.
- `AttendanceSettings.vue`: remove inert dashed "Custom policy creation is not available" box; fix `bg-brand-dark text-white` dark-mode contrast defect.
- `AttendanceList.vue` / `OvertimeManagement.vue`: initialize `activeTab` from first permitted tab, gate `hybrid` tab with `can('attendance-menu')`, remove `animate-pulse` decorative dot on static "Real-time", and ensure `Record Overtime` is reachable when `can('overtime-create')`.
- `MyAttendance.vue`: remove `animate-pulse` decorative dots and verify mobile/tablet/dark mode.

### Domain 3: Payroll & THR
Verified findings to address next:
- `PayrollReadiness.vue`: gate `Go to Generate Payroll` with `can('payroll-create')` so HR (`payroll-readiness-view` only) sees coordination/export without Finance-only payroll generation CTA; fix `slate-*` / `bg-gray-*` dark-mode and responsive two-column stacking on mobile/tablet.
- `PayrollSettings.vue`: remove `backdrop-blur-md shadow-lg` glass/floating sticky footer; align table header `bg-gray-50` to theme tokens.
- `ThrManagement.vue` / `PayrollDashboard.vue` / `PayrollDetail.vue`: verify HR read-only THR view vs Finance mutations, chart dark-mode contrast, and responsive tables.

### Domain 4: Teams, Projects & Workforce Directory / Self-Service
Verified findings to address next:
- `TeamList.vue`: gate `Add Team` with `can('team-create')`; remove inert `Import CSV` button.
- `StaffMemberList.vue` & `ProjectList.vue`: remove inert `Import CSV` buttons.
- `Step2JobInfo.vue`: verify `user.roles` shape parity (`string` vs `{ name }`) for `canAssignRoles`.
- `StaffMemberProfile.vue` & `StaffMemberTeam.vue`: responsive stacking on mobile (`flex-col sm:flex-row`) and remove `hover:shadow-lg` in favor of canonical `hover:ring-2`.
- `ProjectDetail.vue` / `TaskDetailModal.vue`: verify RBAC and remove unused helpers/hover shadows.

### Domain 5: Meetings, Analytics, Settings, Notifications
Verified findings to address next:
- `AnalyticsDashboard.vue` & chart components: `motion-safe:animate-pulse`, dark-mode chart colors, responsive filter bar.
- `Settings.vue` / `Notifications.vue` / `MeetingList.vue`: verify role scoping, keyboard/focus, responsive tables, and `motion-safe:animate-pulse`.
