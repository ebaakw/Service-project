<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Repair / no-op migration for environments where
 * 2026_12_10_123500_add_booking_confirmation_fields_to_orders_table was recorded
 * as ran but columns were never created (partial Cloudways deploy).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        $pendingColumns = [
            'confirmation_state' => static function (Blueprint $table): void {
                $table->string('confirmation_state', 40)->nullable()->after('accepted_at');
            },
            'confirmed_by_user_id' => static function (Blueprint $table): void {
                $table->foreignId('confirmed_by_user_id')->nullable()->after('confirmation_state')
                    ->constrained('users')->nullOnDelete();
            },
            'confirmed_by_role' => static function (Blueprint $table): void {
                $table->string('confirmed_by_role', 30)->nullable()->after('confirmed_by_user_id');
            },
            'confirmation_response_seconds' => static function (Blueprint $table): void {
                $table->unsignedInteger('confirmation_response_seconds')->nullable()->after('confirmed_by_role');
            },
            'escalated_at' => static function (Blueprint $table): void {
                $table->timestamp('escalated_at')->nullable()->after('confirmation_response_seconds');
            },
            'escalation_reason' => static function (Blueprint $table): void {
                $table->text('escalation_reason')->nullable()->after('escalated_at');
            },
            'escalation_status' => static function (Blueprint $table): void {
                $table->string('escalation_status', 40)->nullable()->after('escalation_reason');
            },
            'escalation_handled_at' => static function (Blueprint $table): void {
                $table->timestamp('escalation_handled_at')->nullable()->after('escalation_status');
            },
            'platform_escalated_at' => static function (Blueprint $table): void {
                $table->timestamp('platform_escalated_at')->nullable()->after('escalation_handled_at');
            },
        ];

        $missing = array_filter(
            array_keys($pendingColumns),
            static fn (string $column): bool => ! Schema::hasColumn('orders', $column),
        );

        if ($missing !== []) {
            Schema::table('orders', function (Blueprint $table) use ($pendingColumns, $missing): void {
                foreach ($missing as $column) {
                    $pendingColumns[$column]($table);
                }
            });
        }

        $pendingIndexes = [
            'orders_confirmation_lookup_idx' => ['status', 'confirmation_state', 'accepted_at'],
            'orders_company_escalation_idx' => ['company_id', 'confirmation_state', 'escalated_at'],
            'orders_platform_escalation_idx' => ['platform_escalated_at', 'confirmation_state'],
        ];

        $missingIndexes = array_filter(
            array_keys($pendingIndexes),
            static fn (string $index): bool => ! Schema::hasIndex('orders', $index),
        );

        if ($missingIndexes !== []) {
            Schema::table('orders', function (Blueprint $table) use ($pendingIndexes, $missingIndexes): void {
                foreach ($missingIndexes as $index) {
                    $table->index($pendingIndexes[$index], $index);
                }
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: destructive rollback belongs to the original migration.
    }
};
