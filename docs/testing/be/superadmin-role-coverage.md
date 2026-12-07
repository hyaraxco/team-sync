# Matriks Cakupan Role Superadmin

Status: peta bukti, bukan hasil pengujian baru (`team-sync-q07.3`).
Basis kode: `b8ae5b9` (PR #202). Angka baris menunjuk commit tersebut.

## 1. Permission Superadmin yang di-seed

Sumber: `team-sync-be/database/seeders/PermissionSeeder.php:10-173`.

- Grup permission: 25 (`dashboard`, `profile`, `team`, `staff-member`, `project`,
  `task`, `attendance`, `attendance-correction`, `leave-request`, `payroll`,
  `analytics`, `payslip`, `review-cycle`, `review-self`, `review-manager`, `review`,
  `goal-create`, `goal-assign`, `feedback`, `performance-analytics`, `performance`,
  `meeting`, `overtime`, `settings`, `thr`).
- Total entri: **88**, seluruhnya unik (dihitung dari daftar literal pada file itu;
  tidak ada duplikat).
- Sebelum PR #202 ada 90: grup `license` (`license-view`, `license-manage`) dihapus
  dari seeder (`b8ae5b9`, diff `PermissionSeeder.php` -5 baris).
- Dua migrasi juga membuat permission: `2026_05_07_140704_add_statistic_permissions_to_staff_member_and_team.php`
  (`staff-member-statistic`, `team-statistic`) dan
  `2026_05_08_100000_add_role_alignment_permissions.php` (8 permission audience-scoped).
  Kesepuluhnya **juga** ada di `PermissionSeeder`, jadi tidak ada permission yang
  hanya lahir dari migrasi pada snapshot ini.

Grant Superadmin: `RolePermissionSeeder.php:19-26` — role `superadmin` dibuat lalu
`syncPermissions(Permission::all())`. Ini **snapshot saat seeder berjalan**. Permission
yang ditambahkan migrasi setelah seeding tidak otomatis masuk ke role superadmin
kecuali migrasi itu memberi grant eksplisit (seperti yang dilakukan migrasi 2026-05-07
pada baris 49-58). Tidak ada grant semacam itu untuk 8 permission migrasi 2026-05-08;
saat ini aman karena kedelapannya ada di `PermissionSeeder`, tetapi urutan
migrate-tanpa-seed tetap bisa meninggalkan role superadmin tanpa permission tersebut.

Tidak ada bypass `Gate::before`/`Gate::after` di `app/` maupun `bootstrap/`.
Otoritas superadmin berasal dari permission role ditambah cek role eksplisit
(`hasAnyRole([... 'superadmin'])`) di policy/repository.

## 2. Role management

- Hanya `superadmin` yang boleh memberi/mengubah role istimewa:
  `StaffMemberProfilePolicy::canManageAccount` mengembalikan `true` lebih dulu untuk
  superadmin (`team-sync-be/app/Policies/StaffMemberProfilePolicy.php:108-112`).
  Non-superadmin dibatasi ke role yang sudah ada / `staff`
  (`StaffMemberProfilePolicy.php:114-131`).
- Validasi role menerima kelima role: `StaffMemberProfileStoreRequest.php:44`,
  `StaffMemberProfileUpdateRequest.php:52`.
- UI hanya menampilkan semua role untuk superadmin:
  `team-sync-fe/src/components/admin/staff-member/create/steps/Step2JobInfo.vue:44-58`.

## 3. Bukti yang sudah ada

### 3.1 Permission dan role (unit/feature)

| Bukti | Lokasi | Yang dibuktikan |
|---|---|---|
| `ensures superadmin role has all seeded permissions` | `tests/Unit/RolePermissionMatrixTest.php:45-52` | Jumlah permission role == `Permission::count()`; bukan angka tetap 88 |
| `test_superadmin_has_all_permissions` | `tests/Feature/RolePermissionMatrixTest.php:238-257` | 18 permission kritis (settings, staff, payroll, analytics, THR) ada pada role |
| `test_hr_cannot_create_any_privileged_role` | `tests/Feature/StaffMember/StaffMemberRoleAuthorityTest.php:41-50` | HR ditolak membuat role istimewa, tabel tidak berubah |
| `test_hr_cannot_hide_privileged_creation_among_staff_roles` | `StaffMemberRoleAuthorityTest.php:52-61` | HR tidak bisa menyelipkan `superadmin` di antara `staff` |
| `test_hr_cannot_promote_or_strip_roles…` | `StaffMemberRoleAuthorityTest.php:80-96` | HR tidak bisa promosi/strip role |
| `test_forbidden_role_assignment_is_denied_before_validation…` | `StaffMemberRoleAuthorityTest.php:98-118` | Denial terjadi sebelum validasi membocorkan data |
| `test_superadmin_can_create_each_privileged_role` | `StaffMemberRoleAuthorityTest.php:219-227` | Superadmin membuat role istimewa; tersimpan di DB |
| `test_superadmin_can_change_roles_and_privileged_credentials` | `StaffMemberRoleAuthorityTest.php:230-247` | Perubahan role/email/password superadmin persisten |
| `test_it_creates_one_employee_with_profile…` | `tests/Feature/Seeders/E2ESuperadminSeederTest.php:31-46` | Fixture E2E: 1 user, profil `SUP001`, hanya role `superadmin`, punya `settings-system-manage` |
| `test_it_refuses_to_run_outside_local_or_testing` | `E2ESuperadminSeederTest.php:71-84` | Fixture menolak environment non-local/testing |

### 3.2 Perilaku lintas domain (feature)

| Area | Bukti | Catatan |
|---|---|---|
| Project CRUD non-member | `tests/Feature/Project/ProjectPolicyGapTest.php:152-177` | Superadmin (tanpa profil) create/read/update/delete project; `assertDatabaseHas`/`assertSoftDeleted` = persistence |
| Task read/update/delete | `tests/Unit/Policies/ProjectTaskPolicyTest.php:617-632` | Superadmin **dengan profil** |
| Task collaboration workflow | `ProjectTaskPolicyTest.php:589-603` | Status `todo`/`review` allow; lain deny |
| Moderasi komentar tanpa profil | `tests/Feature/Project/StaffTaskCollaborationSecurityTest.php:227-249` | 200 dan DB berubah |
| Hapus attachment orang lain | `StaffTaskCollaborationSecurityTest.php:303-342` | Superadmin |
| Project leader reassignment | `tests/Feature/Project/ProjectLeaderEndpointsTest.php:43-64` | GET kandidat + PUT leader, DB berubah |
| Analytics global | `tests/Feature/Analytics/PerformanceAnalyticsAuthorizationTest.php:174-214` | Superadmin tetap global walau juga `manager` |
| Analytics agregat | `tests/Feature/Analytics/AnalyticsRepositoryAggregationTest.php:429-513` | Superadmin (baris 490-492) membaca analytics attendance/leave/project/executive dengan angka riil |
| Attendance listing global | `tests/Feature/Attendance/AttendanceFilterTest.php:151-157` | `hr` dan `superadmin` melihat semua baris |
| Overtime approve/reject | `tests/Feature/Overtime/OvertimeControllerTest.php:529-553` | Reject + `assertDatabaseHas` |
| Meeting create | `tests/Feature/Meeting/MeetingCreatePermissionTest.php:90-96` | 201; permission `meeting-create` |
| Goals company-wide | `tests/Feature/Performance/TeamGoalsListingScopeTest.php:141-152` | Superadmin melihat goal semua orang |
| Goal write tanpa profil | `tests/Feature/Performance/GoalAuthorizationTest.php:157-171` | Create/update/delete 201/200, `assigned_by` null |
| Review detail global | `tests/Feature/Performance/ReviewDetailScopeTest.php:48-57` | Superadmin (dengan profil) melihat review tak terkait |
| Review list tanpa profil | `tests/Feature/Performance/ReviewListWithoutStaffProfileTest.php:20-40` | Halaman kosong, bukan 500 |
| Statistik staf global tanpa profil | `tests/Feature/StaffScopeSecurityTest.php:164-174,176-184` | `hr`/`superadmin` override scope manager |
| Rate limit / idempotency | `tests/Feature/Api/ApiRateLimitTest.php:31,72`, `IdempotentRequestTest.php:23,88` | Memakai aktor superadmin, bukan perilaku role |

### 3.3 E2E (fixture ter-seed)

Semua akun superadmin E2E berasal dari `E2ESuperadminSeeder`, dipanggil lewat
`MinimalPayrollE2ESeeder` (`database/seeders/MinimalPayrollE2ESeeder.php:30-37`) dan
`SandboxRoleSeeder` (`database/seeders/SandboxRoleSeeder.php:46-52`). Fixture membuat
profil `SUP001` lengkap (`E2ESuperadminSeeder.php:24-70`).

| Spec | Lokasi | Yang dibuktikan |
|---|---|---|
| login + route admin | `team-sync-fe/e2e/role-navigation.spec.ts:313-336` | Login, dashboard, `/admin/staff-members`, `/admin/settings` |
| workforce + persistensi tim | `role-workforce-behavior.spec.ts:59-80` | Baca detail karyawan, PUT tim tersimpan |
| leave approval | `role-workforce-behavior.spec.ts:210-247` | Approve cuti finance |
| overtime approve | `role-workforce-behavior.spec.ts:249-349` | Rekam + approve overtime |
| settings/analytics scope | `role-shell-behavior.spec.ts:68-155` | `/me` permissions, 200/403 dashboard & analytics, filter settings |
| payroll & THR | `role-finance-project-behavior.spec.ts:17-45,184-215,216-308` | Baca payroll/THR, settings, export |
| performance | `role-performance-behavior.spec.ts:7,54,341,447,479` | Alur review/goal lintas role |

Bukti ini berlaku untuk akun **fixture dengan profil**, bukan akun profileless hasil
bootstrap. Status eksekusi terakhir tidak dicatat di repo ini; `rbac-feature-matrix.md`
menyebut "latest committed-snapshot role acceptance is pending", jadi jangan klaim
hijau.

## 4. Lisensi: superseded, bukan cakupan

Tiket ini menyebut "license assertions". Sub-sistem lisensi **sudah dihapus** pada
PR #202 / `b8ae5b9`:

- `LicenseController`, `LicenseService`, `LicenseRepository`, `License` model,
  `config/license.php`, middleware `EnsureFeatureEnabled`, dan tiga request lisensi
  dihapus (`git show --name-status b8ae5b9`).
- Tabel `licenses` di-drop oleh `2026_12_07_120000_drop_licenses_table.php:13-16`;
  rollback sengaja tidak reversible (`:18-21`).
- Permission `license-view`/`license-manage` dihapus dari seeder (90 → 88).
- Test lisensi dihapus: `tests/Feature/License/*` (3 file) dan
  `tests/Unit/Services/LicenseServiceTest.php`.

Karena itu tidak ada cakupan lisensi yang bisa diuji atau diklaim. Tidak ada sisa
route `/licenses` atau `/setup` di `routes/api.php` (`b8ae5b9` diff menghapus baris
`setup/status`, `setup/doctor`, `setup/bootstrap`). Dokumen arsip yang masih menyebut
`license-view`/`SetupWizard` historis dan bukan kontrak aktif.

## 5. Hasil yang belum terverifikasi

1. **First boot.** Tidak ada endpoint bootstrap dan `DatabaseSeeder` tidak membuat
   superadmin (`database/seeders/DatabaseSeeder.php:14-58`). Tidak ada bukti runtime
   untuk "akun superadmin pertama" yang dibuat tanpa profil; satu-satunya akun
   superadmin yang pernah dieksekusi berasal dari fixture.
2. **`/me` untuk superadmin profileless.** Test yang ada memakai user tanpa role
   (`MeEndpointTest.php:27-35`). Belum ada test yang mengunci
   `employee_profile === null`, `roles === ['superadmin']`, dan daftar `permissions`
   non-kosong pada akun superadmin profileless.
3. **Task create/update untuk superadmin profileless.** Denial berasal dari sumber
   (`ProjectTaskPolicy.php:56-61,109-116`); test yang ada memakai manager tanpa profil
   (`ProjectPermissionOverhaulTest.php:385`) atau superadmin dengan profil
   (`ProjectTaskPolicyTest.php:617`).
4. **Role management oleh manager/finance.** Manager dan finance ditolak membaca
   direktori staf (`tests/Feature/RoleForbiddenAccessTest.php:87-94,150-157`), tetapi
   tidak ada test yang menyatakan mereka ditolak di `POST/PUT /staff-members`.
   Penolakan tulis bersandar pada permission route, bukan test.
5. **Angka permission 88.** Tidak ada assertion angka tetap; unit test membandingkan
   dengan `Permission::count()`. Klaim 88 berasal dari hitungan sumber.
6. **Superadmin profileless di MySQL/browser.** Semua bukti test adalah SQLite
   `:memory:`; E2E memakai fixture berprofil.
7. **Sinkronisasi permission setelah migrasi tanpa seed.** Belum ada test yang
   menjalankan `migrate` tanpa `PermissionSeeder` lalu memeriksa role superadmin.
8. **Persistensi settings sistem oleh superadmin.** E2E membuka `/admin/settings`
   (`role-navigation.spec.ts:330-336`) tetapi tidak menyimpan perubahan konfigurasi
   sistem; persistensi settings hanya diuji untuk HR/Finance (policy/attendance).

## 6. Cek terkecil yang masih hilang (khusus Superadmin)

Positif, denial, dan persistence; masing-masing satu test, fixture disposable,
tanpa menyentuh akun/data nyata.

| # | Jenis | Cek minimal | Alasan |
|---|---|---|---|
| 1 | Positif | Buat user via factory, `syncRoles(['superadmin'])`, tanpa profil → `GET /me` 200, `employee_profile` null, `roles` == `['superadmin']`, `permissions` berisi `settings-system-manage`, `company_timezone` == `Asia/Jakarta` | Menutup butir 2; pola sudah ada di `MeEndpointTest` |
| 2 | Denial | Superadmin profileless → `POST /project-tasks` 403 dengan pesan "not linked to an employee profile"; pastikan `project_tasks` tidak bertambah | Menutup butir 3 dengan aktor yang benar |
| 3 | Denial | Manager dan finance → `POST /staff-members` 403 dan `PUT /staff-members/{id}` 403 (role tidak berubah) | Menutup butir 4 |
| 4 | Persistence | Superadmin → `PUT /projects/{id}` ganti nama, lalu `assertDatabaseHas`; `POST /meetings` 201 lalu `assertDatabaseHas` | Pola sudah ada di `ProjectPolicyGapTest:152-177`; tambahkan aktor tanpa profil |
| 5 | Persistence | Superadmin profileless → `PUT /me` ganti `name` 200, `assertDatabaseHas('users', …)` | Membuktikan self-service akun sistem tidak 500 |
| 6 | Denial | Superadmin profileless → `POST /attendances/check-in` 400 "not linked to a staff profile" dan `attendances` tidak bertambah | Menutup jalur tulis self-service |
| 7 | Positif | Jalankan `migrate` lalu `PermissionSeeder` + `RolePermissionSeeder` (tanpa migrasi tambahan), `assertSame(Permission::count(), superadmin->permissions->count())` | Sudah tercakup unit test; cukup dipertahankan, bukan cek baru |

Urutan prioritas: 1 dan 2 dulu (kontrak identity q07.2), lalu 3 dan 4, lalu 5 dan 6.
Semua bisa memakai `RefreshDatabase` + SQLite tanpa Docker atau database kerja.

## 7. Batas klaim

- Fixture ter-seed (`E2ESuperadminSeeder`) **bukan** bukti first boot. Fixture membuat
  profil karyawan lengkap; bootstrap historis tidak.
- Unit/feature test memakai role dan permission yang di-seed langsung di test; itu
  membuktikan perilaku dengan konfigurasi yang ditentukan test, bukan konfigurasi
  instalasi baru.
- E2E bergantung pada database yang di-reset dan di-seed oleh `e2e-prepare-be.sh`
  (`team-sync-fe/scripts/e2e-prepare-be.sh:50-51`); hasilnya tidak berlaku untuk
  instalasi produksi.
