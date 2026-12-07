# Kontrak Identitas: Superadmin Tanpa Profil Karyawan

Status: kontrak yang didukung (planning, `team-sync-q07.2`).
Basis kode: `b8ae5b9` (PR #202). Semua klaim menunjuk file:baris pada commit tersebut.

## Keputusan

Akun dengan role `superadmin` **tanpa** baris `staff_member_profiles` adalah bentuk
yang didukung, bukan state rusak. Akun ini adalah akun sistem: ia memegang role dan
permission, tetapi bukan karyawan, sehingga tidak memiliki identitas kepegawaian
(`code`, `identity_number`, job information, bank, kontak darurat).

Konsekuensinya mengikat:

- Endpoint yang butuh identitas karyawan menjawab kosong/nol atau 404/403 eksplisit,
  tidak 500 dan tidak mengarang identitas.
- Aksi yang butuh `staff_member_id` untuk menulis (check-in, koreksi absensi,
  komentar/attachment task, pengajuan cuti) ditolak, walaupun pemanggil `superadmin`.
- Akses lintas perusahaan untuk baca (project, task, review, goal, attendance
  administration) tetap diberikan lewat permission dan role, bukan lewat profil.

Fixture QA (`E2ESuperadminSeeder`) membuat profil karyawan lengkap. Itu fixture
pengujian, bukan kontrak bootstrap. Bukti fixture tidak membuktikan perilaku
akun profileless.

## Batas penting: bootstrap tidak lagi berupa endpoint

`SetupController` dan route `setup/status`, `setup/doctor`, `setup/bootstrap` dihapus
pada `b8ae5b9`. Tidak ada endpoint publik yang membuat akun pertama sekarang
(`team-sync-be/routes/api.php:44-56` hanya berisi login, reset, verifikasi email, lalu
grup `auth:sanctum`).

Bentuk akun profileless berasal dari bootstrap historis. Pada versi terakhir yang
masih memilikinya, `bootstrap()` membuat user dan role tanpa profil:

- `SetupController::bootstrap` (sebelum `b8ae5b9`): `User::create([...])` pada baris 151,
  `assignRole('superadmin')` pada baris 158, tanpa penulisan `StaffMemberProfile`.
- Route-nya: `setup/bootstrap` (sebelum `b8ae5b9`, `routes/api.php:52`).

Saat ini akun seperti itu hanya bisa lahir dari seeder, console/tinker, atau operasi
database administratif. `DatabaseSeeder` **tidak** membuat superadmin sama sekali
(`team-sync-be/database/seeders/DatabaseSeeder.php:14-58`; hanya manager, employee,
HR, finance). Artinya perilaku "first boot" untuk superadmin belum punya jalur
eksekusi, dan tidak boleh diklaim terverifikasi.

Skema mendukungnya: `users` tidak mewajibkan profil, dan `staff_member_profiles.user_id`
unik sehingga satu user maksimal satu profil
(`team-sync-be/database/migrations/2025_07_29_071505_create_employee_profiles_table.php:16,36`).

## `/me`

- Route: `team-sync-be/routes/api.php:54` di dalam grup `auth:sanctum` + `throttle:api`
  (baris 53).
- `AuthController::me` memakai `UserResource`
  (`team-sync-be/app/Http/Controllers/AuthController.php:40-53`).
- `AuthRepository::me` memuat `roles`, `permissions`, `staffMemberProfile.company`,
  `staffMemberProfile.jobInformation`
  (`team-sync-be/app/Repositories/AuthRepository.php:29-45`). Relasi yang tidak ada
  tetap "loaded" bernilai null.
- `UserResource`:
  - `employee_profile` dibungkus `whenLoaded('staffMemberProfile')`
    (`team-sync-be/app/Http/Resources/UserResource.php:24`). Laravel mengembalikan
    null bila relasi loaded tapi null, lalu `filter()` mengubah resource ber-resource
    null menjadi `null` (framework v12.74.0,
    `composer.lock:1570`; `Illuminate/Http/Resources/ConditionallyLoadsAttributes.php`
    baris 255-269 dan 36-38). Hasil JSON: `"employee_profile": null`.
  - `roles` dan `permissions` diserialisasi dari relasi yang sudah dimuat
    (`UserResource.php:25-30`); `permissions` berasal dari `getAllPermissions()`,
    jadi akun profileless tetap menerima daftar permission role-nya.
  - `company_timezone` = `staffMemberProfile?->company?->timezone ?? 'Asia/Jakarta'`
    (`UserResource.php:31`). Tanpa profil selalu `Asia/Jakarta`, bukan timezone
    perusahaan dari `company_id` user.
- `PUT /me` (baris 55) profileless aman: `AuthProfileUpdateRequest` hanya mewajibkan
  `name` (`team-sync-be/app/Http/Requests/AuthProfileUpdateRequest.php:20-24`), dan
  `AuthRepository::updateProfile` memakai `staffMemberProfile?->searchable()` serta
  memuat ulang `staffMemberProfile` yang null
  (`team-sync-be/app/Repositories/AuthRepository.php:91,95`).

Bukti test yang ada: `MeEndpointTest::test_returns_default_timezone_when_user_has_no_staff_member_profile`
(`team-sync-be/tests/Feature/Auth/MeEndpointTest.php:27-35`). Belum ada test yang
mengunci `employee_profile === null` maupun isi `permissions` pada payload `/me`;
bagian itu terverifikasi dari sumber, bukan dari test.

## Endpoint self-service yang bergantung profil

Dikelompokkan menurut hasil, bukan menurut niat. Semua baris adalah perilaku sumber
pada commit ini. Baris "halaman kosong" untuk goals/feedback berasal dari bentuk
query (`where('staff_member_id', '')`), bukan dari test yang dijalankan.

| Endpoint | Route | Tanpa profil | Bukti |
|---|---|---|---|
| `GET /my-attendances` | `routes/api.php:109` | `200`, koleksi kosong | `AttendanceRepository.php:110-116` |
| `GET /my-attendance-statistics` | `routes/api.php:110` | `200`, semua angka `0` | `AttendanceRepository.php:133-145` |
| `GET /attendances/last-attendance` | `routes/api.php:111` | `404` "No attendance data for today" | `AttendanceRepository.php:203-209`; `AttendanceController.php:117-125` |
| `GET /my-attendance-corrections` | `routes/api.php:122` | `200`, koleksi kosong | `AttendanceCorrectionRepository.php:51-57` |
| `GET /my-leave-requests` | `routes/api.php:130` | `200`, koleksi kosong | `LeaveRequestRepository.php:108-115` |
| `GET /my-leave-balances` | `routes/api.php:139` | `404` "Employee profile not found." | `LeaveBalanceController.php:29-45` |
| `GET /my-payslips` | `routes/api.php:179` | `404` "Employee Profile Not Found" | `PayslipController.php:35-48` |
| `GET /my-payslips/{id}` | `routes/api.php:180` | `404` | `PayslipController.php:115-123` |
| `GET /overtime/my-overtime` | `routes/api.php:189` | `404` "Staff member profile not found" | `OvertimeController.php:163-171` |
| `GET /my-hybrid-schedule` | `routes/api.php:232` | `404` "Profile not found" | `HybridWorkScheduleController.php:42-56` |
| `GET /my-hybrid-overrides` | `routes/api.php:233` | `404` "Profile not found" | `HybridWorkScheduleController.php:58-75` |
| `GET /dashboard/my-statistics` | `routes/api.php:266` | `200`, semua angka `0` | `DashboardController.php:52-69` |
| `GET /my-profile` | `routes/api.php:74` | `404` (firstOrFail) | `StaffMemberProfileRepository.php:236-251`; `StaffMemberProfileController.php:275-288` |
| `GET /my-team`, `/my-team/members`, `/my-team/projects` | `routes/api.php:79-81` | `404` | `StaffMemberProfileRepository.php:676-747`; `StaffMemberProfileController.php:293-347` |
| `GET /performance/reviews/my-reviews`, `/team-reviews` | `routes/api.php:338-339` | `200`, halaman kosong | `PerformanceReviewController.php:53-65`; `PerformanceReviewRepository.php:193-201,213-219,236-242` |
| `GET /performance/goals/my-goals` | `routes/api.php:356` | `200`, halaman kosong (`staff_member_id = ''`) | `PerformanceGoalController.php:55-60`; `PerformanceGoalRepository.php:16-31` |
| `GET /performance/feedback/received`, `/given` | `routes/api.php:365-366` | `200`, halaman kosong (`''`) | `PerformanceFeedbackController.php:41-54`; `PerformanceFeedbackRepository.php:14-43` |

Write yang butuh identitas ditolak:

| Aksi | Tanpa profil | Bukti |
|---|---|---|
| `POST /attendances/check-in` | `400` "Your user account is not linked to a staff profile. Check-in failed." | `AttendanceRepository.php:227-230`; `AttendanceController.php:134-151` |
| `POST /attendances/check-out` | `400` pesan serupa | `AttendanceRepository.php:291-294` |
| `POST /attendance-corrections` | `400` "… Correction failed." | `AttendanceCorrectionRepository.php:105-109` |
| `POST /leave-requests` | `422` validasi: `prepareForValidation` mengisi `staff_member_id` null, rule `exists` gagal | `LeaveRequestStoreRequest.php:27,47-53` |
| `POST /project-tasks/{id}/comments` | `403` (policy) | `ProjectTaskPolicy.php:248-255`; `ProjectTaskRepository.php:201-208` |
| `POST /project-tasks/{id}/attachments` | `403` (policy) | `ProjectTaskPolicy.php:248-255`; `ProjectTaskRepository.php:280-286` |

Test yang mengunci sebagian perilaku ini:

- `ReviewListWithoutStaffProfileTest.php:20-40` memakai **superadmin tanpa profil**
  dan mengunci halaman kosong pada `my-reviews`/`team-reviews`.
- `LeaveBalanceControllerTest.php:30`, `MyOvertimeEndpointTest.php:69`,
  `MyHybridOverridesTest.php:40` memakai user tanpa profil tanpa role; hasilnya sama
  karena bergantung pada ada/tidaknya profil, bukan pada role.
- `MeEndpointTest.php:27` hanya mengunci `company_timezone`.

## Akses project dan task

Yang **tidak** butuh profil:

- Middleware `EnsureProjectMembership` meloloskan `manager`, `hr`, `superadmin`
  sebelum memeriksa profil
  (`team-sync-be/app/Http/Middleware/EnsureProjectMembership.php:28`).
- `ProjectPolicy::view`/`update` meloloskan superadmin lewat `isPrivilegedRole`
  (`ProjectPolicy.php:29-40,59-71,132-135`); `create`/`delete` hanya butuh permission
  (`ProjectPolicy.php:46-53,77-84`). Superadmin memegang semua permission lewat
  `RolePermissionSeeder.php:26`.
- Baca task: `ProjectTaskRepository::applyCurrentUserReadScope` hanya membatasi role
  `staff` murni, jadi superadmin membaca semua task
  (`ProjectTaskRepository.php:350-356`; `assertCanReadTask` 391-395). Gate route
  `task-list` ada di `ProjectTaskController.php:45-54`.
- Moderasi komentar/attachment orang lain tanpa profil: controller melewati gate
  `collaborate` untuk `manager|superadmin`
  (`ProjectTaskController.php:272-280,306-330,405-420`). Test:
  `StaffTaskCollaborationSecurityTest.php:227,303`.
- Hapus task: `ProjectTaskPolicy::delete` tidak memeriksa profil, hanya
  `isPrivilegedRole` dan status `todo` (`ProjectTaskPolicy.php:215-237`). Jalur
  repository-nya (`ProjectTaskRepository::delete`, baris 177-184) juga tidak
  memakai profil, jadi superadmin profileless dapat menghapus task `todo`.

Yang **butuh** profil, dan karenanya ditolak untuk akun profileless:

- `ProjectTaskPolicy::create` menolak sebelum cek role
  (`ProjectTaskPolicy.php:56-61`: "Your account is not linked to an employee profile.").
  Permission `task-list` saja tidak cukup.
- `ProjectTaskPolicy::update` menolak dengan pesan sama
  (`ProjectTaskPolicy.php:109-116`).
- `ProjectTaskPolicy::collaborate` menolak (`ProjectTaskPolicy.php:248-255`).

Kontrak tidak menjanjikan pembuatan task untuk akun profileless, dan tidak boleh
diubah tanpa tiket policy terpisah. Bypass membership bukan pengganti policy task.

Satu inkonsistensi multi-role yang perlu diketahui: scope baca task dan project
menentukan "employee murni" dari ada/tidaknya role `staff`, bukan dari
`superadmin`. Akun yang memegang `superadmin` **dan** `staff` tanpa profil akan
masuk cabang employee murni dan menerima daftar kosong, karena `1 = 0`
(`ProjectTaskRepository.php:350-356`) dan cabang yang sama di
`ProjectRepository.php:47-62`. Akun `superadmin` tunggal tidak terkena.

Test yang ada: `ProjectPermissionOverhaulTest:385` menguji manager tanpa profil
(ditolak `403`) pada jalur yang sama; `ProjectTaskPolicyTest:617` menguji otoritas
superadmin dengan profil. Tidak ada test khusus "superadmin tanpa profil ditolak
membuat task"; perilaku itu terverifikasi dari sumber.

## Batas eksplisit

1. Tidak ada jalur bootstrap aplikasi lagi (`b8ae5b9`). Pembuatan akun awal
   profileless adalah operasi administratif, bukan kontrak endpoint.
2. `company_timezone` untuk akun profileless selalu `Asia/Jakarta`, walaupun user
   memiliki `company_id` dan perusahaan punya timezone lain
   (`UserResource.php:31`; `User::booted` mengisi `company_id`,
   `team-sync-be/app/Models/User.php:42-51`). Ini batas yang diketahui.
3. Semua bukti di atas adalah sumber dan test SQLite. Tidak ada verifikasi MySQL,
   browser, atau data produksi pada review ini.
4. Tidak ada perubahan akun/data LP3ES, tidak ada seeder/migrasi yang dijalankan.
