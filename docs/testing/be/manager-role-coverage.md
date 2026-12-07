# Matriks cakupan role Manager

> Tiket: `team-sync-q07.6` (planning only). Dokumen ini memetakan otoritas Manager dari
> `PermissionSeeder`, `RolePermissionSeeder`, `routes/api.php`, policy, controller middleware,
> dan test yang sudah ada. Status **Terverifikasi** berarti ada test sumber yang mengunci
> perilaku; **Belum terverifikasi** berarti tidak ada. Tidak ada suite yang dijalankan untuk
> dokumen ini — ini inventaris sumber, bukan hasil run baru. Fixture yang dirujuk adalah akun
> E2E sintetis `yudhis@teamsync.com` (Manager) dan akun role lain di seeder E2E; tidak ada
> akun atau data LP3ES yang disentuh.

## Aturan yang wajib dipertahankan

**Project read yang diizinkan policy TIDAK sama dengan otoritas tulis tim.** Tiga sumbu
berbeda dan jangan disamakan:

| Sumbu | Cakupan sebenarnya | Sumber |
|---|---|---|
| Baca project | Manager membaca **semua** project (repository hanya mem-scope role `staff`), dan `EnsureProjectMembership` melewati `manager`. | `ProjectRepository::getAll`, `EnsureProjectMembership` |
| Tulis project | `ProjectPolicy::update` mengizinkan Manager untuk **project mana pun** (`isPrivilegedRole`); `delete` hanya butuh `project-delete`. **Tidak** dibatasi tim yang dipimpin. | `ProjectPolicy::update`/`delete` |
| Tulis tim | `TeamPolicy::update`/`delete`/`manageMember` butuh `team-edit`/`team-delete` **dan** `canManageTeam` (`team_lead_id === user->id` atau HR/Superadmin). **Hanya tim yang dipimpin.** | `TeamPolicy::canManageTeam` |

Konsekuensinya: "Manager bisa membuka project X" tidak berarti "Manager boleh menulis tim di
project X", dan sebaliknya "Manager memimpin tim Y" tidak membatasi tulis project ke Y saja.
Tabel di bawah memisahkan ketiganya secara eksplisit.

## Permission Manager

Sumber: [`RolePermissionSeeder.php`](../../../team-sync-be/database/seeders/RolePermissionSeeder.php).

Baseline self-service (sama dengan Staff) plus:

- Dashboard: `dashboard-menu`, `dashboard-view`, `dashboard-team-view`
- Tim: `team-menu`, `team-statistic`, `team-list`, `team-create`, `team-edit`, `team-delete`, `team-view`
- Project: `project-menu`, `project-statistic`, `project-list`, `project-create`, `project-edit`, `project-delete`
- Task: `task-menu`, `task-list` **saja** (komentar seeder: CRUD didelegasikan ke project leader)
- Attendance: `attendance-menu`, `attendance-list`, `attendance-correction-list`, `attendance-correction-approve`
- Leave: `leave-request-list`, `leave-request-approve`
- Overtime: `overtime-list`, `overtime-create`, `overtime-approve`
- Performance: `review-manager-submit`, `goal-assign-team`, `feedback-give`, `performance-analytics-view`
- Analytics: `analytics-menu`, `analytics-team-view`, `analytics-performance-view`, `analytics-project-view`
- Meeting: `meeting-list`

Manager **tidak** memiliki `staff-member-*`, `payroll-*`, `thr-*`, `analytics-view`/`analytics-hr-view`/
`analytics-finance-view`, `dashboard-hr-view`/`dashboard-finance-view`/`dashboard-system-view`,
`settings-*`, `review-cycle-manage`, `review-calibrate`, `review-assign-reviewer`,
`task-create`, `task-edit`, `task-delete`. Dikunci oleh
[`RolePermissionMatrixTest.php`](../../../team-sync-be/tests/Feature/RolePermissionMatrixTest.php)
(`test_manager_has_team_scoped_permissions`, `test_manager_lacks_company_wide_permissions`) dan
[`tests/Unit/RolePermissionMatrixTest.php`](../../../team-sync-be/tests/Unit/RolePermissionMatrixTest.php).

**Nuansa penting — seeder bukan gerbang task.** Route task hanya menuntut `task-list`, dan
`ProjectTaskPolicy` yang memutuskan. Policy secara eksplisit mengizinkan Manager membuat,
mengubah field saat `todo`, dan menghapus task `todo`, meskipun seeder tidak memberi
`task-create`/`task-edit`/`task-delete`. Bukti: `StaffProjectTaskAuthorizationTest::test_manager_can_create_task_with_any_status`
(HTTP `201`) dan `ProjectTaskPolicyTest::test_manager_can_create_task_freely`. Jangan mengklaim
Manager "tidak bisa menulis task" berdasarkan seeder saja.

## Matriks cakupan

| Area | Skenario | Hasil server yang diharapkan | Middleware / gate | Bukti yang ada | Status | Kasus yang hilang |
|---|---|---|---|---|---|---|
| Tim — baca | `GET /api/v1/teams`, `/teams/all/paginated`, `/teams/{id}` | `200` untuk **semua** tim (Manager punya `team-list`); `TeamPolicy::view` mengizinkan pemegang `team-list` | `PermissionMiddleware` pada salah satu `team-list`, `team-create`, `team-edit`, `team-delete` | `TeamPaginationTest::test_manager_team_pages_filter_by_user_leader_status_department_and_search` (hanya jalur berfilter) | Terverifikasi sebagian | Test eksplisit bahwa Manager membaca tim yang **tidak** ia pimpin tanpa filter, dan `GET /teams/{id}` untuk tim lain. |
| Tim — tulis | `PUT /api/v1/teams/{id}`, `DELETE /teams/{id}` pada tim yang dipimpin | `200` | `team-edit` / `team-delete` + `TeamPolicy::canManageTeam` | `GoalAuthorizationTest::test_team_mutations_require_permission_and_leadership_or_privileged_role`; `role-workforce-behavior.spec.ts` (`manager changes a led team but cannot mutate another leader's team`) | Terverifikasi | — |
| Tim — tulis | `PUT`/`DELETE` pada tim yang dipimpin orang lain | `403`, state tidak berubah | `TeamPolicy::canManageTeam` | `GoalAuthorizationTest` (provider `$other`); E2E workforce (rename tim lain `403` + nama asli tetap) | Terverifikasi | — |
| Tim — tulis | `POST /teams/{id}/add-member`, `/remove-member` pada tim dipimpin vs tidak | `200` vs `403` | `team-edit` + `TeamPolicy::manageMember` | `GoalAuthorizationTest::test_team_mutations_require_permission_and_leadership_or_privileged_role` | Terverifikasi | — |
| Tim — baca statistik | `GET /api/v1/teams/statistics`, `/teams/{id}/statistics` | `200` (agregat company-wide) | `team-statistic` | `TeamStatisticsTest` (hanya HR) | Belum terverifikasi | Manager sebagai aktor; apakah statistik tim yang tidak dipimpin memang boleh. |
| Project — baca | `GET /api/v1/projects`, `/all/paginated`, `/projects/{id}`, `/members`, `/squad-summary` | `200` untuk project mana pun, termasuk Manager tanpa profil/tim (bukan anggota) | `project-list`, `project-create`, `project-edit`, `project-delete`; `EnsureProjectMembership` melewati `manager`; `ProjectPolicy::view` mengizinkan privileged | `ProjectPolicyGapTest::test_privileged_non_members_can_create_read_update_and_delete_projects` (provider `manager`, user tanpa profil/tim); `ProjectPaginationTest::test_manager_can_read_other_project_data_with_filters`; `ProjectSquadSummaryTest::test_manager_can_fetch_project_squad_summary` | Terverifikasi | `ProjectMembershipMiddlewareTest::test_manager_bypasses_membership_check` **tidak** membuktikan bypass non-anggota: Manager di test itu anggota tim project. |
| Project — tulis | `PUT /api/v1/projects/{id}` pada project yang **tidak** dipimpin timnya | `200` (policy mengizinkan Manager untuk semua project) | `project-edit` + `ProjectPolicy::update` (`isPrivilegedRole`) | `ProjectPolicyGapTest::test_manager_can_update_project`, `::test_privileged_non_members_can_create_read_update_and_delete_projects` (provider `manager`) | Terverifikasi (perilaku saat ini) | **Tidak ada test yang menolak** Manager menulis project di luar tim yang dipimpin. Batas "tulis tim" tidak diterapkan ke project; perlu keputusan produk sebelum diklaim sebagai kontrol. |
| Project — tulis | `POST /api/v1/projects`, `DELETE /projects/{id}` | `201` / `200` | `project-create` / `project-delete` + policy | `ProjectPolicyGapTest::test_privileged_non_members_can_create_read_update_and_delete_projects` (provider `manager`) | Terverifikasi | — |
| Project — leader | `GET /projects/{id}/eligible-leaders`, `PUT /projects/{id}/leader` | `200`; kandidat harus anggota aktif tim project | `project-edit` + `ProjectMembershipService::reassignLeader` | `ProjectPermissionOverhaulTest::test_manager_can_update_project_leader`, `::test_manager_cannot_assign_non_member_as_project_leader`, `::test_manager_cannot_assign_resigned_staff_as_project_leader` | Terverifikasi | — |
| Project — leader | `GET /projects/{id}/eligible-leaders` oleh non-manager/staff | `403` | `project-edit` | `ProjectPermissionOverhaulTest::test_get_eligible_leaders_denies_non_manager`, `::test_get_eligible_leaders_denies_staff` | Terverifikasi | — |
| Task — baca | `GET /api/v1/project-tasks`, `/all/paginated`, `/projects/{id}/tasks` | `200` untuk semua project (Manager bukan "pure employee") | `task-list` + `applyCurrentUserReadScope` (hanya mem-scope role `staff`) | `ProjectPaginationTest::test_manager_can_read_other_project_data_with_filters` | Terverifikasi | — |
| Task — tulis | `POST /api/v1/project-tasks` | `201`, termasuk status bebas dan assignee anggota project | `task-list` lolos; `ProjectTaskPolicy::create` mengizinkan Manager | `StaffProjectTaskAuthorizationTest::test_manager_can_create_task_with_any_status`, `::test_manager_can_assign_task_to_project_member`, `::test_manager_cannot_assign_task_to_non_project_member` | Terverifikasi | Test HTTP bahwa Manager membuat task di project **yang bukan** timnya (policy saat ini mengizinkan). |
| Task — tulis | `PUT /project-tasks/{id}`: field hanya saat `todo`; `review→done`/`review→rejected`; `todo→cancelled` | `200` untuk transisi valid; `403` untuk field saat `in_progress`/`review`, dan reject tanpa alasan | `ProjectTaskPolicy::update` | `ProjectTaskPolicyTest::test_manager_can_edit_task_fields_when_todo`, `::test_manager_cannot_edit_task_fields_when_in_progress`, `::test_manager_can_approve_task_review_to_done`, `::test_manager_can_reject_task_with_reason`, `::test_manager_cannot_reject_task_without_reason`; `project-task-lifecycle.spec.ts` T9/T10 | Terverifikasi | — |
| Task — tulis | `DELETE /project-tasks/{id}` | `200` hanya saat `todo`; `403` saat `in_progress` | `ProjectTaskPolicy::delete` | `ProjectTaskPolicyTest::test_manager_can_delete_todo_task`, `::test_manager_cannot_delete_in_progress_task` | Terverifikasi (unit) | — |
| Task — kolaborasi | `POST` comment/attachment saat `todo` atau `review`; `403` saat `in_progress`/`rejected` | `201` / `403` | `ProjectTaskPolicy::collaborate` | `ProjectTaskPolicyTest::test_manager_can_collaborate_on_todo_task`, `::test_manager_cannot_collaborate_on_in_progress_task`, `::test_manager_cannot_collaborate_on_rejected_task`; `StaffTaskCollaborationSecurityTest::test_manager_can_update_any_comment`, `::test_manager_can_delete_any_attachment` | Terverifikasi | — |
| Attendance — baca | `GET /api/v1/attendances/all/paginated`, `/attendances`, `/attendances/{id}` | Hanya karyawan tim yang dipimpin (`team_members` aktif + `job_information.team_id`); detail di luar scope `404` | `attendance-list` + `ScopesManagerAttendance` / `scopeAttendanceQueryForManager` | `AttendanceFilterTest::test_manager_employee_lists_only_include_current_reports_from_led_teams` | Terverifikasi | — |
| Attendance — statistik | `GET /api/v1/attendances/statistics` | Hanya agregat tim yang dipimpin; HR tetap company-wide | `attendance-list` + scope manager | `AttendanceStatisticsScopeTest::test_manager_statistics_scope_every_metric_and_hr_statistics_remain_company_wide` | Terverifikasi | — |
| Koreksi — baca | `GET /api/v1/attendance-corrections/all/paginated`, `/{id}` | Hanya koreksi karyawan tim dipimpin; detail asing `403` | `attendance-correction-list` + `getById` scope manager | `AttendanceFilterTest::test_manager_employee_lists_only_include_current_reports_from_led_teams` (detail asing `403`) | Terverifikasi | — |
| Koreksi — approve | `POST /attendance-corrections/{id}/approve`, `/reject` di tim dipimpin | `200`, attendance diperbarui; self-approval `403` | `attendance-correction-approve` + `getById` + `ensureNotSelfApproval` | Tidak ada test Manager; `AttendanceCorrectionControllerTest` memakai HR | Belum terverifikasi | Approve oleh Manager pada tim dipimpin, penolakan di luar tim, dan self-approval. |
| Leave — baca | `GET /api/v1/leave-requests`, `/all/paginated`, `/{id}` | Hanya pengajuan karyawan tim dipimpin; asing `403` | `leave-request-list` + `authorizeManagerScope` | `role-workforce-behavior.spec.ts` (`finance owns its leave request, manager is scoped out…`: `GET leave-requests/{id}` → `403`) | Terverifikasi (E2E saja) | **Tidak ada test Pest** untuk scope Manager di `LeaveRequestRepository::authorizeManagerScope`. |
| Leave — approve | `POST /leave-requests/approve/{id}`, `/reject/{id}`, `/bulk-action` | `200` untuk tim dipimpin; `403` di luar tim; `403` self-approval | `leave-request-approve` + `authorizeManagerScope` + `ensureNotSelfApproval` | E2E workforce (approve asing `403`); `LeaveRequestBulkActionTest` hanya HR | Terverifikasi (E2E saja) | Test Pest Manager: approve/reject/bulk di dalam vs di luar tim, dan self-approval. |
| Leave — policy | `GET /api/v1/attendance-policies`, `/leave-entitlements`; `PUT` keduanya | `200` baca; `403` tulis | `attendance-menu` baca; `settings-hr-manage` tulis | `role-workforce-behavior.spec.ts` (`manager reads attendance policies but cannot change company policy`) | Terverifikasi (E2E saja) | Test Pest untuk `403` tulis oleh Manager. |
| Overtime | `GET /api/v1/overtime`, `/overtime/summary`, `/{id}`; `POST /{id}/approve`, `/reject` | Hanya record tim dipimpin; lintas tim `403` dan record tidak berubah | `overtime-list` / `overtime-approve` + scope manager | `OvertimeControllerTest::test_manager_list_and_summary_are_scoped_to_managed_teams`, `::test_manager_cross_team_show_approve_reject_denied_with_403_and_record_unmutated` | Terverifikasi | — |
| Overtime | `POST /api/v1/overtime` | `201`; Manager boleh membuat untuk karyawan lain | `overtime-create`; `StoreOvertimeRequest` hanya menimpa `staff_member_id` untuk role `staff` | Tidak ada test Manager | Belum terverifikasi | Apakah Manager boleh membuat overtime untuk karyawan di luar timnya; belum ada gate scope. |
| Review — kepemilikan | `GET /api/v1/performance/reviews/{id}` | `200` hanya jika reviewee diri sendiri, reviewer yang ditugaskan, atau pemegang `review-calibrate`/`review-assign-reviewer`; selain itu `403` | `review-self-submit` + pengecekan `show()` | `ReviewDetailScopeTest`; E2E performance (Manager membaca review Finance yang ditugaskan ke HR → `403`) | Terverifikasi | — |
| Review — manager | `GET /reviews/team-reviews`, `POST /reviews/{id}/manager-assessment` | Hanya review dengan `reviewer_id` = profil Manager; assessment oleh non-reviewer `403` | `review-manager-submit` + `submitManagerAssessment` | `PerformanceReadEndpointTest::test_team_reviews_returns_assigned_reviews_not_all_reviews_in_a_led_team`; `ReviewerChainTest` (`prevents non-reviewer from submitting manager assessment`); E2E performance (full journey) | Terverifikasi | Test Pest HTTP untuk assessment oleh reviewer yang benar (jalur sukses hanya di E2E). |
| Review — kalibrasi | `GET /reviews/pending-calibration`, `POST /reviews/{id}/calibrate` | `403` untuk Manager | `review-calibrate` → tidak dimiliki Manager | `RolePermissionMatrixTest::test_manager_lacks_company_wide_permissions`; `role-performance-behavior.spec.ts` | Terverifikasi | — |
| Goal | `POST /api/v1/performance/goals` dengan `staff_member_id` anggota tim dipimpin | `201`; `assigned_by` = profil Manager | `goal-create-own` (route) + `PerformanceGoalPolicy::canAccessStaffMember` | `GoalAuthorizationTest::test_manager_assignment_requires_current_membership_in_a_led_team`; E2E performance (`Manager assigns a goal inside their led team…`) | Terverifikasi | — |
| Goal | `POST`/`GET`/`PUT`/`DELETE` untuk karyawan **di luar** tim dipimpin | `403`; state tidak berubah | `PerformanceGoalPolicy::canAccessStaffMember` | `GoalAuthorizationTest::test_manager_assignment_requires_current_membership_in_a_led_team`, `::test_goal_id_access_uses_current_team_not_assigner`; E2E performance (Finance goal `403`) | Terverifikasi | — |
| Goal | `GET /performance/goals/team-goals` | Hanya goal anggota tim dipimpin (pivot aktif atau `job_information`); anggota keluar tidak muncul | `goal-assign-team` | `TeamGoalsListingScopeTest::test_manager_sees_goals_of_led_team_members`, `::test_manager_sees_goals_via_job_information_team`, `::test_manager_does_not_see_goals_of_departed_members` | Terverifikasi | — |
| Feedback | `GET /performance/feedback/recipients`, `POST /performance/feedback` | Hanya anggota tim dipimpin; di luar tim `403`; payload recipient tidak membocorkan data sensitif | `feedback-give` + service scope | `FeedbackRecipientScopeTest::test_manager_receives_only_led_team_members_and_cannot_send_feedback_outside_led_teams`; E2E performance | Terverifikasi | — |
| Analytics | `GET /analytics/performance/team-summary`, `/goal-completion-rate`, `/feedback-metrics` | `200` hanya dengan `team_id` tim dipimpin; tanpa `team_id` `422`; tim lain `403` | `analytics-performance-view` + `PerformanceAnalyticsRequest` + scope repository | `PerformanceAnalyticsAuthorizationTest::test_manager_can_read_only_led_team_performance_and_active_member_metrics`, `::test_manager_cannot_omit_or_coerce_team_scope_or_read_company_metrics` | Terverifikasi | — |
| Analytics | `GET /analytics/company-summary`, `/rating-distribution`, `/workforce`, `/attendance`, `/leave`, `/payroll` | `403` | `analytics-hr-view` / `analytics-finance-view` → tidak dimiliki Manager | `RoleForbiddenAccessTest::test_manager_cannot_access_hr_analytics`, `::test_manager_cannot_access_payroll_analytics`; `PerformanceAnalyticsAuthorizationTest` | Terverifikasi | — |
| Analytics | `GET /api/v1/analytics/projects` | `200` (project analytics, bukan data tim) | `analytics-project-view` | `RoleForbiddenAccessTest::test_manager_can_access_project_analytics` | Terverifikasi (hanya status ≠ 403) | Isi metrik tidak diperiksa; tidak ada scope tim untuk project analytics. |
| Dashboard | `GET /dashboard/team-pulse`, `POST /dashboard/team-pulse/{id}/nudge` | `200` untuk anggota tim dipimpin; di luar tim `404`; Staff `403` | `review-manager-submit` + `resolveManagedTeamIds` | `TeamPulseControllerTest::test_manager_can_get_team_pulse_sorted_by_risk`; `TeamPulseNudgePermissionTest::test_staff_user_without_permission_gets_403_on_nudge`, `::test_user_with_permission_can_nudge_team_member` | Terverifikasi | Test nudge ke karyawan **di luar** tim dipimpin (saat ini hanya `404` lewat query, tidak dikunci test). |
| Dashboard | `GET /dashboard/statistics`, `/today-attendance-overview` | `403` | `dashboard-hr-view` | `RoleForbiddenAccessTest::test_manager_cannot_access_company_dashboard_statistics` | Terverifikasi | — |
| Staff directory | `GET /staff-members`, `/all/paginated`, `/statistics`, `/{id}` | `403` | `staff-member-*` → tidak dimiliki Manager | `RoleForbiddenAccessTest::test_manager_cannot_access_staff_directory`; `role-button-matrix.spec.ts` | Terverifikasi | — |
| Staff statistik | `GET /staff-members/{id}/performance-statistics` | `200` untuk anggota tim dipimpin; `403` untuk tim lain dan untuk anggota yang sudah keluar | `profile-view` + `StaffMemberProfileService::getPerformanceStatistics` | `StaffScopeSecurityTest::test_manager_cannot_view_employee_in_a_team_they_do_not_lead`, `::test_manager_can_view_employee_through_active_team_membership`, `::test_manager_cannot_view_former_team_member_with_current_job_in_another_team`, `::test_manager_cannot_view_employee_through_deleted_job_information` | Terverifikasi (scope service; permission disiapkan manual di test, bukan dari seeder) | Perhatikan: ini **pengecualian** terhadap `403` direktori staff; Manager tidak punya daftar tetapi bisa membaca statistik anak buah. |
| Payroll | `GET/POST /api/v1/payrolls/*`, `/payroll-settings*`, `/my-payslips` (admin) | `403` untuk semua operasi admin payroll | `payroll-*` / `settings-finance-manage` → tidak dimiliki Manager | `PayrollAuthorizationTest::test_manager_has_no_payroll_access`; `PayslipAccessTest::test_internal_admin_roles_can_access_only_their_own_paid_payslips` | Terverifikasi | — |
| Payslip | `GET /my-payslips/{id}` milik karyawan lain | `404` (bukan `403`) | `payslip-view` + `findOwnedPaidPayslipOrFail` | `PayslipAccessTest::test_internal_admin_roles_can_access_only_their_own_paid_payslips` (aktor `yudhis@teamsync.com`); `role-finance-project-behavior.spec.ts` | Terverifikasi | — |
| Meeting | `GET /meetings`, `/meetings/{id}`, `/meetings/upcoming` | Hanya meeting tim aktif; `403` di luar itu | `meeting-list` / `meeting-menu` + `getTeamIdsForScope` | `StaffScopeSecurityTest::test_manager_can_view_only_meetings_in_active_teams`; E2E workforce | Terverifikasi | — |
| Meeting | `POST /api/v1/meetings` | `403` (Manager tidak punya `meeting-create`) | `PermissionMiddleware::using('meeting-create')` | `MeetingCreatePermissionTest::test_manager_without_meeting_create_gets_403` | Terverifikasi | — |
| Profil sendiri | `GET /my-profile`, `PUT /me` | `200` | `profile-view`; `auth:sanctum` | `StaffMemberProfileEndpointTest::test_internal_admin_roles_can_access_their_own_profile_payload`; `role-shell-behavior.spec.ts` | Terverifikasi | — |

## Ringkasan dipimpin vs tidak terkait

| Objek | Tim/project yang dipimpin | Di luar itu | Bukti kunci |
|---|---|---|---|
| Tim (tulis) | `200` | `403` + state tetap | `GoalAuthorizationTest`, E2E workforce |
| Tim (baca) | `200` | `200` (Manager punya `team-list`) | `TeamPaginationTest` |
| Project (baca) | `200` | `200` (policy privileged, termasuk user tanpa profil) | `ProjectPolicyGapTest`, `ProjectPaginationTest` |
| Project (tulis) | `200` | `200` (policy privileged — **bukan** scope tim) | `ProjectPolicyGapTest` |
| Task (baca/tulis) | `200` | `200` (policy privileged; hanya role `staff` yang di-scope) | `ProjectTaskPolicyTest`, `StaffProjectTaskAuthorizationTest` |
| Attendance (baca) | `200` | list kosong / detail `404` | `AttendanceFilterTest` |
| Koreksi (baca) | `200` | detail `403` | `AttendanceFilterTest` |
| Koreksi (approve) | belum diuji | belum diuji | — |
| Leave (baca/approve) | belum diuji (Pest) | `403` (E2E) | E2E workforce |
| Overtime | `200` | `403` + record tidak berubah | `OvertimeControllerTest` |
| Review | hanya review yang ditugaskan | `403` | `ReviewDetailScopeTest`, `ReviewerChainTest` |
| Goal | anggota tim dipimpin | `403` | `GoalAuthorizationTest`, `TeamGoalsListingScopeTest` |
| Feedback | anggota tim dipimpin | `403` | `FeedbackRecipientScopeTest` |
| Analytics performa | `200` dengan `team_id` dipimpin | `403` / `422` | `PerformanceAnalyticsAuthorizationTest` |
| Team pulse | anggota tim dipimpin | `404` nudge | `TeamPulseNudgePermissionTest` |

## Nuansa multi-role yang belum diuji

`LeaveRequestRepository::getManageableEmployeeIdsForManager` hanya memeriksa
`$user->hasRole('manager')` dan **tidak** mengecualikan `hr`/`superadmin`, berbeda dari
`ScopesManagerAttendance` (dipakai attendance, koreksi, dan policy mismatch) serta
`AttendanceCorrectionRepository::getById`, yang keduanya memakai
`hasRole('manager') && ! hasAnyRole(['hr','superadmin'])`. Akibatnya akun Manager yang juga
HR akan tetap ter-scope ke tim yang dipimpin pada list/detail leave, meskipun komentar
repository menyatakan HR/Superadmin bypass. Tidak ada test multi-role untuk leave; jangan
mengklaim kedua jalur konsisten.

## Bagian matriks yang paling lemah buktinya

Dua area:

1. **Scope approve/deny leave dan koreksi oleh Manager.** `LeaveRequestRepository::authorizeManagerScope`
   dan `AttendanceCorrectionRepository::getById` adalah satu-satunya gerbang "di luar tim →
   `403`" untuk keputusan approval, tetapi tidak ada satu pun test Pest yang menjalankan Manager
   sebagai aktor approval. Satu-satunya bukti adalah E2E `role-workforce-behavior.spec.ts`, yang
   bergantung pada fixture seed E2E dan tidak berjalan di CI default. Artinya regresi pada
   `getManageableEmployeeIdsForManager` (mis. lupa filter `left_at`, atau `job_information`
   yang sudah dihapus) hanya tertangkap jika E2E dijalankan.
2. **Batas tulis project.** Policy saat ini memberi Manager otoritas tulis company-wide
   (`ProjectPolicy::isPrivilegedRole`), sehingga "dipimpin vs tidak terkait" **tidak** berbeda
   untuk project. Test yang ada (`ProjectPolicyGapTest`) justru mengunci bahwa Manager boleh
   mengubah project non-anggota. Ini bertentangan dengan asumsi umum "Manager hanya menulis tim
   yang dipimpin" dan harus diputuskan secara produk sebelum diklaim sebagai kontrol; jangan
   menyamakannya dengan `TeamPolicy::canManageTeam`.

## Kasus yang masih hilang (ringkas)

- Pest: Manager approve/reject leave di dalam vs di luar tim; bulk-action dengan campuran ID.
- Pest: Manager approve/reject koreksi di dalam vs di luar tim, plus self-approval.
- Pest: Manager `403` saat `PUT` attendance policy dan leave entitlement.
- Pest: Manager membuat/mengubah task di project yang tidak terkait timnya (keputusan policy).
- Pest: Manager membuat overtime untuk karyawan di luar timnya (apakah diizinkan?).
- Test: nudge team pulse ke karyawan di luar tim dipimpin (`404` vs `403`).
- Test: Manager membaca `teams/statistics` dan `analytics/projects` sebagai aktor, bukan hanya HR.
- Browser: journey approval Manager dari UI (leave + koreksi + overtime) dengan konfirmasi
  state setelah reload, di luar cerita project lifecycle di `team-sync-q07.9`.

## Cara memverifikasi ulang

Jalankan hanya suite yang terdampak pada database test Pest (SQLite `:memory:`):

```sh
cd team-sync-be
php artisan config:clear
php artisan test \
    tests/Feature/RolePermissionMatrixTest.php \
    tests/Unit/RolePermissionMatrixTest.php \
    tests/Feature/RoleForbiddenAccessTest.php \
    tests/Feature/StaffScopeSecurityTest.php \
    tests/Feature/Team/TeamPaginationTest.php \
    tests/Feature/Team/TeamStatisticsTest.php \
    tests/Feature/Attendance/AttendanceFilterTest.php \
    tests/Feature/Attendance/AttendanceStatisticsScopeTest.php \
    tests/Feature/Overtime/OvertimeControllerTest.php \
    tests/Feature/Performance/GoalAuthorizationTest.php \
    tests/Feature/Performance/TeamGoalsListingScopeTest.php \
    tests/Feature/Performance/FeedbackRecipientScopeTest.php \
    tests/Feature/Performance/ReviewDetailScopeTest.php \
    tests/Feature/Performance/ReviewerChainTest.php \
    tests/Feature/Performance/PerformanceReadEndpointTest.php \
    tests/Feature/Analytics/PerformanceAnalyticsAuthorizationTest.php \
    tests/Feature/Dashboard/TeamPulseControllerTest.php \
    tests/Feature/Dashboard/TeamPulseNudgePermissionTest.php \
    tests/Feature/Payroll/PayrollAuthorizationTest.php \
    tests/Feature/Project/ProjectPaginationTest.php \
    tests/Feature/Project/ProjectMembershipMiddlewareTest.php \
    tests/Feature/Project/ProjectPolicyGapTest.php \
    tests/Feature/Project/ProjectPermissionOverhaulTest.php \
    tests/Feature/Project/StaffProjectTaskAuthorizationTest.php \
    tests/Feature/Project/StaffTaskCollaborationSecurityTest.php \
    tests/Unit/Policies/ProjectTaskPolicyTest.php
```

Batas: status adalah keberadaan test sumber, bukan hasil eksekusi baru. Suite Pest memakai
SQLite `:memory:` dengan `QUEUE_CONNECTION=sync`, jadi perilaku MySQL, queue worker, dan
notifikasi nyata tidak terbukti. Bukti E2E hanya valid pada backend disposable yang di-pin
dan tidak dijalankan oleh dokumen ini.
