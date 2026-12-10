<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            foreach ([
                'orders_confirmation_lookup_idx',
                'orders_company_escalation_idx',
                'orders_platform_escalation_idx',
            ] as $index) {
                if (Schema::hasIndex('orders', $index)) {
                    $table->dropIndex($index);
                }
            }

            if (Schema::hasColumn('orders', 'confirmed_by_user_id')) {
                $table->dropConstrainedForeignId('confirmed_by_user_id');
            }

            $columns = array_values(array_filter([
                Schema::hasColumn('orders', 'confirmation_state') ? 'confirmation_state' : null,
                Schema::hasColumn('orders', 'confirmed_by_role') ? 'confirmed_by_role' : null,
                Schema::hasColumn('orders', 'confirmation_response_seconds') ? 'confirmation_response_seconds' : null,
                Schema::hasColumn('orders', 'escalated_at') ? 'escalated_at' : null,
                Schema::hasColumn('orders', 'escalation_reason') ? 'escalation_reason' : null,
                Schema::hasColumn('orders', 'escalation_status') ? 'escalation_status' : null,
                Schema::hasColumn('orders', 'escalation_handled_at') ? 'escalation_handled_at' : null,
                Schema::hasColumn('orders', 'platform_escalated_at') ? 'platform_escalated_at' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
