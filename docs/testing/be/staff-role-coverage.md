# Matriks cakupan role Staff

> Tiket: `team-sync-q07.5` (planning only). Dokumen ini memetakan otoritas Staff dari
> `PermissionSeeder`, `RolePermissionSeeder`, `routes/api.php`, controller middleware, dan
> test yang sudah ada. Status **Terverifikasi** berarti ada test sumber yang mengunci
> perilaku tersebut; **Belum terverifikasi** berarti tidak ada test yang mengunci. Tidak ada
> suite yang dijalankan untuk dokumen ini — status adalah inventaris sumber, bukan hasil run
> baru. Fixture yang dirujuk adalah akun E2E sintetis `*@teamsync.com`; tidak ada akun atau
> data LP3ES yang disentuh.

Cerita multi-actor penuh (project, task, leader) berada di tiket terpisah
`team-sync-q07.9` dan sengaja tidak diduplikasi di sini.

## Permission Staff

Sumber: [`RolePermissionSeeder.php`](../../../team-sync-be/database/seeders/RolePermissionSeeder.php).

Baseline self-service (dimiliki semua role):

`profile-menu`, `profile-view`, `attendance-my-attendances`, `attendance-my-statistics`,
`attendance-last-attendance`, `attendance-check-in`, `attendance-check-out`,
`attendance-correction-create`, `leave-request-menu`, `leave-request-create`,
`leave-request-my-requests`, `payslip-view`, `performance-menu`, `review-self-submit`,
`goal-create-own`, `meeting-menu`.

Tambahan khusus Staff:

`dashboard-menu`, `dashboard-view`, `dashboard-self-view`, `team-view`, `project-menu`,
`project-list`, `task-menu`, `task-list`, `task-edit`, `overtime-create`, `meeting-list`.

Staff **tidak** memiliki `task-create`, `task-delete`, `staff-member-*`, `attendance-list`,
`attendance-correction-list`, `attendance-correction-approve`, `leave-request-list`,
`leave-request-approve`, `payroll-*`, `analytics-*`, `team-list`, `team-create`, `team-edit`,
`team-delete`. Dikunci oleh
[`RolePermissionMatrixTest.php`](../../../team-sync-be/tests/Feature/RolePermissionMatrixTest.php)
(`test_staff_has_self_service_permissions`, `test_staff_lacks_admin_permissions`).

Catatan middleware: `routes/api.php` hanya memasang `auth:sanctum` dan `throttle:api` pada
grup utama. Permission per-aksi dipasang oleh controller melalui `HasMiddleware` +
`Spatie\Permission\Middleware\PermissionMiddleware`; `EnsureProjectMembership` dipasang di
route. Kolom middleware di bawah menyebut sumber yang sebenarnya.

## Matriks cakupan

| Area | Skenario | Hasil server yang diharapkan | Middleware / gate | Bukti yang ada | Status | Kasus yang hilang |
|---|---|---|---|---|---|---|
| Profil | `GET /api/v1/my-profile` milik sendiri | `200`, payload lengkap termasuk `identity_number`, `job_information.monthly_salary` | `auth:sanctum` + `PermissionMiddleware::using('profile-view')` (`StaffMemberProfileController::getMyProfile`) | `StaffMemberProfileEndpointTest::test_employee_my_profile_payload_matches_the_fields_used_by_the_ui`, `::test_it_exposes_sensitive_data_for_users_viewing_their_own_profile` | Terverifikasi | Tidak ada. Endpoint memang tidak menerima ID target. |
| Profil | `GET /api/v1/staff-members/{id}` untuk profil orang lain | `403` | `PermissionMiddleware` pada salah satu `staff-member-list`, `staff-member-create`, `staff-member-edit`, `staff-member-delete` → Staff tidak punya satu pun | `StaffMemberProfileEndpointTest::test_staff_cannot_access_staff_directory_show_endpoint` | Terverifikasi | — |
| Profil | `GET /api/v1/staff-members`, `/all/paginated`, `/statistics` | `403` | Gate permission yang sama | `RoleForbiddenAccessTest::test_staff_cannot_access_staff_directory` | Terverifikasi | — |
| Profil | `PUT /api/v1/me` mengubah nama/foto sendiri | `200`; hanya `name`, `password`, `profile_photo` yang divalidasi, field lain diabaikan; file salah tipe `422` | `auth:sanctum` + `AuthProfileUpdateRequest` (tanpa permission) | `AuthEdgeCaseTest::test_profile_update_with_invalid_file_type_returns_422`; `role-shell-behavior.spec.ts` (`${role}: employee identity and own profile changes persist`) | Terverifikasi | — |
| Tim | `GET /api/v1/my-team`, `/my-team/members`, `/my-team/projects` | `200`; hanya tim aktif milik sendiri | `PermissionMiddleware::using('team-view')` + repository resolusi tim dari profil pemanggil | `MyTeamReadEndpointTest::test_members_returns_only_current_members_of_the_assigned_team`, `::test_projects_returns_only_projects_for_the_active_team_when_no_team_is_assigned`; `StaffMemberProfileEndpointTest::test_my_team_endpoint_falls_back_to_active_team_member_when_job_information_team_is_missing` | Terverifikasi | `GET /api/v1/teams/{id}` untuk tim lain (harus `403` karena Staff tidak punya `team-list`) tidak punya test. |
| Attendance | `GET /api/v1/my-attendances` | `200`; `staff_member_id` selalu milik pemanggil | `PermissionMiddleware::using('attendance-my-attendances')` + filter `staff_member_id` di repository | `role-workforce-behavior.spec.ts` (`${role} reads only personal attendance…` untuk `employee`); `DualRoleSelfServiceAccessTest` menguji role admin, bukan `staff` | Terverifikasi (E2E saja) | Tidak ada test Pest yang menjalankan role `staff` pada `/my-attendances`. |
| Attendance | `GET /api/v1/my-attendance-statistics` | `200`; hanya data sendiri | `attendance-my-attendances` + filter profil di repository | `AttendanceSickDaysCountTest::test_sick_days_are_counted_correctly_in_my_statistics` | Terverifikasi | Agregat lintas bulan dan isolasi antar karyawan tidak diuji. |
| Attendance | `GET /api/v1/attendances`, `/all/paginated`, `/attendances/{id}` | `403` | `PermissionMiddleware::using(['attendance-list'])` → Staff tidak punya | `role-workforce-behavior.spec.ts` (`employee cannot read attendance administration…` → `/attendances/all/paginated` `403`) | Terverifikasi sebagian (E2E) | Tidak ada test untuk `/attendances` (index) dan `/attendances/{id}` oleh role `staff`; E2E hanya menutup `/all/paginated`. |
| Attendance | `POST /api/v1/attendances/check-in`, `/check-out` | `201`/`200`; `staff_member_id` payload diabaikan; periode `review`/`locked` ditolak | `attendance-check-in` / `attendance-check-out` + repository memakai profil pemanggil | `AttendanceCheckInActualWorkModeTest::test_staff_member_id_payload_is_ignored_on_check_in` (dan 3 test mode kerja), `AttendanceDuplicateCheckInTest::test_duplicate_check_in_returns_error`, `AttendanceCorrectionGuardTest::test_employee_cannot_check_out_when_period_is_review` | Terverifikasi | — |
| Koreksi | `POST /api/v1/attendance-corrections` untuk attendance sendiri | `201`, status `pending` | `attendance-correction-create`; repository membandingkan `attendance.staff_member_id` dengan profil pemanggil | `AttendanceCorrectionControllerTest::test_employee_can_submit_attendance_correction` | Terverifikasi (hanya jalur sukses) | Pengajuan untuk attendance karyawan lain: repository melempar `AuthorizationException`, tetapi `store()` menangkap `\Exception` lebih dulu sehingga respons saat ini `400`, bukan `403`. Tidak ada test yang mengunci angka ini. |
| Koreksi | `GET /api/v1/my-attendance-corrections` | `200`; hanya koreksi sendiri | `attendance-correction-create` (dipasang pada `getMyCorrections`) + filter profil | `AttendanceCorrectionControllerTest::test_employee_can_list_only_their_own_corrections` | Terverifikasi | — |
| Koreksi | `GET /api/v1/attendance-corrections/{id}` milik orang lain | `403` | `attendance-correction-list` → Staff tidak punya, sehingga `403` sebelum scope repository | Tidak ada test Staff; `AttendanceFilterTest` menguji jalur Manager | Belum terverifikasi | Test Staff `403` untuk detail koreksi asing. |
| Leave | `POST /api/v1/leave-requests` | `201`; `staff_member_id` dipaksa dari sesi oleh `LeaveRequestStoreRequest::prepareForValidation` | `leave-request-create` | `attendance-flow.spec.ts` (`employee can submit a leave request`); `CutiBersamaValidationTest` (role `staff`, hanya memastikan bukan `422`) | Terverifikasi (E2E + Pest parsial) | Tidak ada test yang mengirim `staff_member_id` asing dan memastikan nilainya ditimpa. |
| Leave | `GET /api/v1/my-leave-requests` | `200`; hanya pengajuan sendiri, jendela 7 hari terakhir | `leave-request-my-requests` + filter `staff_member_id` | Tidak ada test yang memakai role `staff` (`DualRoleSelfServiceAccessTest` memakai role admin) | Belum terverifikasi | Assertion `200` dan isi: record karyawan lain tidak boleh muncul. |
| Leave | `GET /api/v1/my-leave-balances` | `200` saldo sendiri; `404` bila tanpa profil | `leave-request-my-requests` | `LeaveBalanceControllerTest::test_get_my_balances_gracefully_handles_user_without_employee_profile` (hanya jalur tanpa profil) | Belum terverifikasi | Happy path saldo milik Staff sendiri. |
| Leave | `GET /api/v1/leave-requests`, `/leave-requests/{id}`, `POST /leave-requests/approve/{id}` | `403` | `leave-request-list` / `leave-request-approve` → Staff tidak punya | Tidak ada test Staff | Belum terverifikasi | Test `403` Staff pada ketiga endpoint. |
| Leave | `POST /api/v1/leave-requests/{id}/proof` | `200` untuk pengajuan sendiri; `403` untuk pengajuan orang lain; `422` bila bukan `sick_leave` | `leave-request-create` + `authorizeProofUpload` | `LeaveRequestProofUploadTest::test_employee_can_upload_sick_leave_proof_for_own_request`, `::test_employee_cannot_upload_proof_for_other_employee_leave_request` | Terverifikasi | — |
| Payslip | `GET /api/v1/my-payslips`, `/my-payslips/{id}`, `/payslips/{id}/download` | `200` hanya untuk payroll berstatus `paid` milik sendiri; payslip orang lain `404` | `PermissionMiddleware::using('payslip-view')` + `findOwnedPaidPayslipOrFail` | `PayslipAccessTest::test_employee_can_list_view_and_download_only_their_paid_payslip`; `role-finance-project-behavior.spec.ts` (staff owned vs manager foreign `404`) | Terverifikasi | — |
| Payslip | `GET /api/v1/payrolls/*` | `403` | `payroll-list` / `payroll-create` / `payroll-process` → Staff tidak punya | `PayrollAuthorizationTest::test_employee_has_no_admin_payroll_access` | Terverifikasi | — |
| Project | `GET /api/v1/projects`, `/projects/all/paginated` | `200`; hanya project tempat tim aktif pemanggil atau yang ia pimpin | `PermissionMiddleware` pada salah satu `project-list`, `project-create`, `project-edit`, `project-delete` + scope repository khusus Staff | `ProjectPaginationTest::test_staff_project_pages_use_current_membership_leadership_and_filters` | Terverifikasi | — |
| Project | `GET /api/v1/projects/{id}`, `/members` di project bukan anggota | `403` | `EnsureProjectMembership` + `ProjectPolicy::view` | `ProjectMembershipMiddlewareTest::test_staff_outsider_blocked_from_non_member_project`, `::test_staff_member_can_access_own_project` | Terverifikasi | — |
| Project | `POST/PUT/DELETE /api/v1/projects` | `403` | `project-create` / `project-edit` / `project-delete` → Staff tidak punya | `ProjectPolicyGapTest::test_non_privileged_outsiders_cannot_mutate_projects_or_bypass_policy` (provider `staff`) | Terverifikasi | — |
| Task | `GET /api/v1/project-tasks`, `/all/paginated`, `/projects/{id}/tasks` | `200`; hanya task yang ditugaskan, task di project yang ia pimpin, atau project tim aktif | `PermissionMiddleware::using(['task-list'])` + `applyCurrentUserReadScope`; `/projects/{id}/tasks` juga `EnsureProjectMembership` | `ProjectPaginationTest::test_staff_task_pagination_excludes_other_projects_but_includes_direct_assignments`, `::test_task_pages_include_current_team_projects_but_not_former_team_projects` | Terverifikasi | — |
| Task | `GET /api/v1/project-tasks/{id}` di project bukan anggota | `403` | `task-list` + `ProjectTaskPolicy::view` + `assertCanReadTask` | `StaffTaskCollaborationSecurityTest::test_staff_cannot_view_task_from_non_member_project` | Terverifikasi | — |
| Task | `PUT /api/v1/project-tasks/{id}` transisi `todo→in_progress`, `in_progress→review`, `rejected→in_progress` (hanya bila `needs_revision`) | `200`; field lain ditolak `403` | `task-list` + `ProjectTaskPolicy::update` | `ProjectTaskPolicyTest` (unit) `test_staff_can_transition_todo_to_in_progress`, `::test_staff_can_transition_in_progress_to_review`, `::test_staff_cannot_transition_todo_to_done`, `::test_staff_cannot_change_task_name`; `project-task-lifecycle.spec.ts` T8 | Terverifikasi | Tidak ada test HTTP Pest yang memastikan status tersimpan di DB setelah transisi Staff. |
| Task | `POST /api/v1/project-tasks` | `403` (Staff tidak membuat task) | `task-list` lolos, tetapi `ProjectTaskPolicy::create` menolak role non-manager/non-leader | `StaffProjectTaskAuthorizationTest::test_staff_cannot_create_task_on_own_project`, `::test_staff_cannot_create_task_assigning_to_other_employee` | Terverifikasi | — |
| Task | `DELETE /api/v1/project-tasks/{id}` | `403` | `ProjectTaskPolicy::delete` | `ProjectTaskPolicyTest::test_staff_cannot_delete_task` | Terverifikasi (unit) | — |
| Task | `POST /project-tasks/{id}/comments`, `/attachments` saat `in_progress`; ditolak saat `review`/`done` | `201` / `403` | `task-list` + `ProjectTaskPolicy::collaborate` | `StaffProjectTaskAuthorizationTest::test_staff_can_comment_on_task_in_progress`, `::test_staff_cannot_comment_on_task_in_review_status`; `StaffTaskCollaborationSecurityTest` | Terverifikasi | — |
| Meeting | `GET /api/v1/meetings`, `/meetings/{id}`, `/meetings/upcoming` | `200` hanya untuk meeting tim aktif sendiri; `403` di luar itu | `meeting-list` / `meeting-menu` + `getTeamIdsForScope` | `StaffScopeSecurityTest::test_staff_cannot_view_meeting_from_other_team`, `::test_staff_can_view_meeting_from_own_team`, `::test_staff_meetings_index_only_shows_own_team_meetings` | Terverifikasi | — |
| Meeting | `POST /api/v1/meetings` | `403` | `PermissionMiddleware::using('meeting-create')` | `MeetingCreatePermissionTest::test_staff_user_without_meeting_create_gets_403` | Terverifikasi | — |
| Dashboard | `GET /api/v1/dashboard/my-statistics` | `200` | `PermissionMiddleware::using(['dashboard-view'])` | `RoleForbiddenAccessTest::test_staff_can_access_own_employee_statistics` | Terverifikasi | — |
| Dashboard | `GET /api/v1/dashboard/statistics`, `/today-attendance-overview`, `/team-pulse` | `403` | `dashboard-hr-view` / `review-manager-submit` → Staff tidak punya | `RoleForbiddenAccessTest::test_staff_cannot_access_company_dashboard_statistics`, `::test_staff_cannot_access_team_pulse` | Terverifikasi | — |
| Analytics | `GET /api/v1/analytics/*` | `403` | `analytics-*` → Staff tidak punya | `RoleForbiddenAccessTest::test_staff_cannot_access_analytics` | Terverifikasi | — |
| Overtime | `GET /api/v1/overtime` (daftar admin) dan `POST /overtime/{id}/approve` | `403` | `overtime-list` / `overtime-approve` → Staff tidak punya | `OvertimeControllerTest::test_user_without_permission_cannot_list_overtime`, `::test_user_without_permission_cannot_approve_overtime` (aktor `staff`) | Terverifikasi | — |
| Overtime | `GET /api/v1/overtime/my-overtime` | `200`; hanya record sendiri | **Tidak ada permission middleware** — hanya `auth:sanctum`; controller memakai profil pemanggil | `MyOvertimeEndpointTest::test_overtime_lists_only_the_employees_records_and_can_filter_and_paginate_them` | Terverifikasi | Endpoint self-service ini tidak dijaga permission; tidak ada test yang mengunci keputusan itu. |
| Overtime | `POST /api/v1/overtime` | `201`; `staff_member_id` dipaksa dari sesi untuk role `staff` | `overtime-create` + `StoreOvertimeRequest::prepareForValidation` | Tidak ada test untuk role `staff`; `OvertimeControllerTest::test_authorized_user_can_create_overtime_record` memakai HR | Belum terverifikasi | Test IDOR: Staff mengirim `staff_member_id` karyawan lain dan memastikan record tetap miliknya. |
| Notifikasi | `GET /api/v1/my-notifications`, `/unread-count`, `POST /my-notifications/{id}/mark-as-read` | `200`; hanya notifikasi milik pemanggil; notifikasi pengguna lain `404` | `auth:sanctum` saja (tanpa permission) | `MyNotificationsTest::test_it_returns_latest_notifications_for_authenticated_user_with_default_limit`, `::test_it_returns_unread_count_for_authenticated_user_only`, `::test_user_cannot_mark_another_users_notification_as_read` | Terverifikasi | Test ini memakai user tanpa role; tidak ada variasi role `staff`. |

## Ringkasan record sendiri vs record orang lain

| Objek | Record sendiri | Record orang lain | Bukti kunci |
|---|---|---|---|
| Profil | `200` via `/my-profile` | `403` via `/staff-members/{id}` | `StaffMemberProfileEndpointTest` |
| Attendance | `200` via `/my-attendances` | `403` via `/attendances/all/paginated` (E2E); `/{id}` belum diuji | E2E workforce |
| Koreksi | `201` + `200` riwayat sendiri | detail asing `403` lewat permission (belum diuji); pengajuan asing saat ini `400` | `AttendanceCorrectionControllerTest` (hanya jalur milik sendiri) |
| Leave | `201` + `200` riwayat sendiri | list/approve asing `403` (belum diuji); bukti asing hanya upload proof `403` | `LeaveRequestProofUploadTest` |
| Payslip | `200` + PDF, hanya status `paid` | `404` (sengaja, tidak membocorkan keberadaan) | `PayslipAccessTest` |
| Task | baca/ubah status task yang ditugaskan | `403` untuk task project bukan anggota | `ProjectPaginationTest`, `StaffTaskCollaborationSecurityTest` |

## Journey browser self-service berikutnya yang masih hilang

Bukti browser yang ada: navigasi role, clock-in view, pengajuan leave, daftar koreksi
sendiri, payslip detail + download, dan transisi task Staff
(`role-navigation.spec.ts`, `attendance-flow.spec.ts`, `role-workforce-behavior.spec.ts`,
`role-finance-project-behavior.spec.ts`, `project-task-lifecycle.spec.ts` T8).

Yang belum ada sebagai journey browser:

1. **Pengajuan koreksi attendance dari `My Attendance`** — buka modal koreksi pada record
   hari ini, isi alasan, submit, lalu konfirmasi baris baru muncul di tab Corrections dengan
   status `pending` setelah reload. Komponen dan store sudah ada
   (`MyAttendance.vue`, `attendanceCorrection.js`, `AttendanceCorrectionsList.vue`), tetapi
   tidak ada spec E2E yang menekan tombol submit.
2. **Konfirmasi isolasi record asing dari UI** — membuka detail koreksi milik karyawan lain
   lewat URL langsung dan memastikan UI menampilkan penolakan tanpa membocorkan data. Saat
   ini hanya API yang diuji (`AttendanceFilterTest`, E2E workforce), bukan alur browser.
3. **Riwayat koreksi sendiri setelah submit** — memastikan daftar tidak berisi koreksi
   karyawan lain dan status terbarui setelah reload (belum ada assertion browser).

Pengajuan leave, payslip, dan task sudah tercakup; jangan menambah duplikat untuk ketiganya.

## Cara memverifikasi ulang

Jalankan hanya suite yang terdampak, pada database test yang dikelola Pest (SQLite
`:memory:`), setelah `config:clear`:

```sh
cd team-sync-be
php artisan config:clear
php artisan test \
    tests/Feature/RolePermissionMatrixTest.php \
    tests/Feature/RoleForbiddenAccessTest.php \
    tests/Feature/StaffScopeSecurityTest.php \
    tests/Feature/StaffMember/StaffMemberProfileEndpointTest.php \
    tests/Feature/StaffMember/MyTeamReadEndpointTest.php \
    tests/Feature/Attendance/AttendanceCorrectionControllerTest.php \
    tests/Feature/Attendance/AttendanceFilterTest.php \
    tests/Feature/Leave/LeaveRequestProofUploadTest.php \
    tests/Feature/Payroll/PayslipAccessTest.php \
    tests/Feature/Project/ProjectPaginationTest.php \
    tests/Feature/Project/ProjectMembershipMiddlewareTest.php \
    tests/Feature/Project/StaffTaskCollaborationSecurityTest.php \
    tests/Unit/Policies/ProjectTaskPolicyTest.php
```

Batas: status di tabel adalah keberadaan test sumber, bukan hasil eksekusi baru. Test Pest
berjalan pada SQLite `:memory:`, sehingga perilaku MySQL, queue, dan notifikasi nyata tidak
terbukti. Bukti E2E hanya valid untuk backend disposable yang di-pin; dokumen ini tidak
menjalankannya.
