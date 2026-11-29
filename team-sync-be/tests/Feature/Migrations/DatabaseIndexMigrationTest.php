<?php

namespace Tests\Feature\Migrations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseIndexMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'database/migrations/2026_11_29_100000_optimize_payroll_details_and_notifications_indexes.php';

    public function test_migration_drops_redundant_payroll_detail_index_and_adds_notifications_sort_index(): void
    {
        $this->assertPayrollDetailsHasOnlyUniqueIndex();
        $this->assertTrue(Schema::hasIndex('notifications', ['notifiable_type', 'notifiable_id', 'created_at']));
    }

    public function test_rollback_and_remigrate_restore_and_reapply_both_indexes(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::PATH, '--realpath' => false])
            ->assertSuccessful();

        $payrollDetailIndexes = Schema::getIndexes('payroll_details');
        $plainIndexes = array_values(array_filter(
            $payrollDetailIndexes,
            static fn (array $index): bool => ! $index['unique']
                && ! $index['primary']
                && $index['columns'] === ['payroll_id', 'staff_member_id']
        ));

        $this->assertCount(1, $plainIndexes);
        $this->assertSame('payroll_details_payroll_id_employee_id_index', $plainIndexes[0]['name']);
        $this->assertFalse(Schema::hasIndex('notifications', ['notifiable_type', 'notifiable_id', 'created_at']));

        $this->artisan('migrate', ['--path' => self::PATH, '--realpath' => false])
            ->assertSuccessful();

        $this->assertPayrollDetailsHasOnlyUniqueIndex();
        $this->assertTrue(Schema::hasIndex('notifications', ['notifiable_type', 'notifiable_id', 'created_at']));
    }

    private function assertPayrollDetailsHasOnlyUniqueIndex(): void
    {
        $indexes = Schema::getIndexes('payroll_details');

        $uniqueIndexes = array_values(array_filter(
            $indexes,
            static fn (array $index): bool => $index['unique']
                && $index['columns'] === ['payroll_id', 'staff_member_id']
        ));

        $plainIndexes = array_values(array_filter(
            $indexes,
            static fn (array $index): bool => ! $index['unique']
                && ! $index['primary']
                && $index['columns'] === ['payroll_id', 'staff_member_id']
        ));

        $this->assertCount(1, $uniqueIndexes);
        $this->assertCount(0, $plainIndexes);
    }
}
