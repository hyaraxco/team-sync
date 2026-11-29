# Team Sync 4au: Paginate Meilisearch Staff Search

Status: TESTING
Ticket: team-sync-4au
Branch: ghostex/eefbd64a
Base: origin/main at bd4d46b4471e181e9b1503775d69f017eb1a18b6

## Scope

- `team-sync-be/app/Repositories/StaffMemberProfileRepository.php`: bound staff search retrieval for paginated results and restore Scout hit ordering after Eloquent hydration.
- `team-sync-be/app/Models/StaffMemberProfile.php`: include numeric `created_at` timestamp in `toSearchableArray()`.
- `team-sync-be/config/scout.php`: configure Meilisearch `sortableAttributes` on `created_at` for `StaffMemberProfile`.
- `team-sync-be/tests/Unit/Models/StaffMemberProfileTest.php`: update searchable array test.
- `team-sync-be/tests/Feature/StaffMember/StaffMemberProfileSearchPaginationTest.php`: regression tests for page boundaries, bounded retrieval, and `created_at DESC` order preservation across broad and filtered searches.
- This plan document.

No shared API or auth changes.

## Acceptance Criteria

- Broad matching searches fetch only the requested page of search results (no full-keys loading).
- `created_at DESC` observable ordering is preserved across page boundaries for both broad and filtered searches.
- Eloquent models hydrated via `whereIn` are explicitly restored to the Scout hit sequence.
- Total count, current page, per-page size, last page, and page boundaries remain correct.
- Existing database filters and eager-loaded staff relations remain intact.
- Focused backend tests and full composer tests pass.

## Deployment Notes

- Deploying to environments with Meilisearch requires syncing index settings:
  ```bash
  php artisan scout:sync-index-settings
  ```
  This registers `created_at` as a sortable attribute in Meilisearch.

## Verification

- `vendor/bin/pint --test` passed on all modified files.
- `StaffMemberProfileSearchPaginationTest` passed (2 tests, 29 assertions).
- `StaffMemberProfileTest` passed (10 tests, 12 assertions).
- Full `composer test` passed.
