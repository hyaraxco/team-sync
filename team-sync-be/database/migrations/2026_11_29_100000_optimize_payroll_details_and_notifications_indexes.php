<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PAYROLL_DETAILS_INDEX = 'payroll_details_payroll_id_employee_id_index';

    private const NOTIFICATIONS_INDEX = 'notifications_notifiable_created_at_index';

    public function up(): void
    {
        $redundantIndexes = array_values(array_filter(
            Schema::getIndexes('payroll_details'),
            static fn (array $index): bool => ! $index['unique']
                && ! $index['primary']
                && $index['columns'] === ['payroll_id', 'staff_member_id']
        ));

        if ($redundantIndexes !== []) {
            Schema::table('payroll_details', static function (Blueprint $table) use ($redundantIndexes): void {
                foreach ($redundantIndexes as $index) {
                    $table->dropIndex($index['name']);
                }
            });
        }

        if (! Schema::hasIndex('notifications', self::NOTIFICATIONS_INDEX)
            && ! Schema::hasIndex('notifications', ['notifiable_type', 'notifiable_id', 'created_at'])) {
            Schema::table('notifications', static function (Blueprint $table): void {
                $table->index(['notifiable_type', 'notifiable_id', 'created_at'], self::NOTIFICATIONS_INDEX);
            });
        }
    }

    public function down(): void
    {
        $hasPlainIndex = false;

        foreach (Schema::getIndexes('payroll_details') as $index) {
            if (! $index['unique']
                && ! $index['primary']
                && ($index['name'] === self::PAYROLL_DETAILS_INDEX
                    || $index['columns'] === ['payroll_id', 'staff_member_id'])) {
                $hasPlainIndex = true;
                break;
            }
        }

        if (! $hasPlainIndex) {
            Schema::table('payroll_details', static function (Blueprint $table): void {
                $table->index(['payroll_id', 'staff_member_id'], self::PAYROLL_DETAILS_INDEX);
            });
        }

        if (Schema::hasIndex('notifications', self::NOTIFICATIONS_INDEX)) {
            Schema::table('notifications', static function (Blueprint $table): void {
                $table->dropIndex(self::NOTIFICATIONS_INDEX);
            });
        }
    }
};
