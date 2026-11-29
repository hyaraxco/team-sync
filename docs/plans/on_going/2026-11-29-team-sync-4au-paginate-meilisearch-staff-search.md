# Team Sync 4au: Paginate Meilisearch Staff Search and Filters

Status: TESTING
Ticket: team-sync-4au
Branch: fix/team-sync-4au-project-index-sync
Base: origin/main at 7a7c500521e9b22ffc70139d8445a93ea0c2d8b2

## Scope

- `team-sync-be/app/Repositories/StaffMemberProfileRepository.php`: apply all supported filters (`status`, `employment_type`, `work_location`, `project_ids`) in Scout before pagination; explicitly restore hydrated Eloquent models to the Scout hit sequence.
- `team-sync-be/app/Models/StaffMemberProfile.php`: include numeric `created_at` timestamp, `status`, `employment_type`, `work_location`, and `project_ids` (from led projects and active team memberships) in `toSearchableArray()`.
- `team-sync-be/app/Models/JobInformation.php`: add `$touches = ['staffMember']` to auto-sync Scout on job info mutations.
- `team-sync-be/app/Models/TeamMember.php`: add `$touches = ['staffMember']` to auto-sync Scout on team membership mutations.
- `team-sync-be/app/Repositories/ProjectRepository.php`: invalidate and reindex affected StaffMemberProfiles after commit for project creation, update, deletion, and team assignment (attach/detach).
- `team-sync-be/app/Services/ProjectMembershipService.php`: invalidate and reindex old and new project leaders after commit upon leader reassignment.
- `team-sync-be/config/scout.php`: configure Scout `'after_commit' => true`, Meilisearch `sortableAttributes` (`created_at`) and `filterableAttributes` (`status`, `employment_type`, `work_location`, `project_ids`).
- `team-sync-be/tests/Unit/Models/StaffMemberProfileTest.php`: update searchable array test.
- `team-sync-be/tests/Feature/StaffMember/StaffMemberProfileSearchPaginationTest.php`: regression tests for broad and all filtered searches (`status`, `employment_type`, `work_location`, `project_id`), asserting `keysCalls === 0` and `created_at DESC` ordered models across page boundaries.
- `team-sync-be/tests/Feature/StaffMember/StaffMemberProjectIndexInvalidationTest.php`: regression tests for project create/update/delete, team attach/detach, leader reassignment, and transaction rollback index safety.
- This plan document.

## Acceptance Criteria

- Broad matching searches and all filtered searches fetch only the requested page of results from Scout/Meilisearch.
- No `getAll()->keys()` materialization when search is provided (`keysCalls === 0`).
- `created_at DESC` observable ordering is preserved across page boundaries for broad and filtered searches.
- Eloquent models hydrated via `whereIn` are explicitly restored to the Scout hit sequence.
- Project membership semantics are faithfully preserved (matching project leader and active team members whose team is assigned to the project).
- Total count, current page, per-page size, last page, and page boundaries remain correct.
- Existing non-search database queries remain intact.
- Focused backend tests and full composer tests pass.

## Deployment Notes

- Deploying to environments with Meilisearch requires syncing index settings and re-indexing existing documents:
  ```bash
  php artisan scout:sync-index-settings
  php artisan scout:import "App\Models\StaffMemberProfile"
  ```
  `scout:sync-index-settings` registers `created_at` as a sortable attribute and `status`, `employment_type`, `work_location`, and `project_ids` as filterable attributes in Meilisearch. `scout:import` ensures pre-existing documents include the numeric `created_at` timestamp and filterable attributes.

## Verification

- `vendor/bin/pint --test` passed on all modified files.
- `StaffMemberProfileSearchPaginationTest` passed (4 tests, 45 assertions).
- `StaffMemberProfileTest` passed (10 tests, 12 assertions).
- Full `composer test` passed.
