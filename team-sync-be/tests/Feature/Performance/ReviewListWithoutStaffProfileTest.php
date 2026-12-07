<?php

use App\Models\PerformanceReview;
use App\Models\PerformanceReviewCycle;
use App\Models\StaffMemberProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Regression: a user with the review permission but no StaffMemberProfile made
 * the review endpoints 500 with a TypeError (null passed to a string param),
 * which the SPA rendered as "Something went wrong" on the Performance tabs.
 */
it('returns an empty review list for an account without a staff profile', function (string $endpoint) {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    // superadmin holds review-self-submit and review-manager-submit but is
    // created without a staff profile by the seeder.
    $user = User::factory()->create();
    $user->syncRoles(['superadmin']);

    expect($user->staffMemberProfile)->toBeNull();

    Sanctum::actingAs($user);

    $response = $this->getJson($endpoint)->assertOk();

    expect($response->json('data.data'))->toBe([])
        ->and($response->json('data.total'))->toBe(0);
})->with([
    'my reviews' => '/api/v1/performance/reviews/my-reviews',
    'team reviews' => '/api/v1/performance/reviews/team-reviews',
]);

it('still scopes reviews to the reviewer when a staff profile exists', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    $manager = User::factory()->create();
    $manager->syncRoles(['manager']);
    $managerProfile = StaffMemberProfile::factory()->create(['user_id' => $manager->id]);
    $employee = StaffMemberProfile::factory()->create();
    $otherEmployee = StaffMemberProfile::factory()->create();
    $otherReviewer = StaffMemberProfile::factory()->create();
    $cycle = PerformanceReviewCycle::factory()->active()->create();

    $assigned = PerformanceReview::create([
        'cycle_id' => $cycle->id,
        'staff_member_id' => $employee->id,
        'reviewer_id' => $managerProfile->id,
        'status' => 'pending_manager',
    ]);
    PerformanceReview::create([
        'cycle_id' => $cycle->id,
        'staff_member_id' => $otherEmployee->id,
        'reviewer_id' => $otherReviewer->id,
        'status' => 'pending_manager',
    ]);

    Sanctum::actingAs($manager);

    $response = $this->getJson('/api/v1/performance/reviews/team-reviews')->assertOk();

    expect($response->json('data.total'))->toBe(1)
        ->and($response->json('data.data.0.id'))->toBe($assigned->id);
});
