<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('confirmation_state', 40)->nullable()->after('accepted_at');
            $table->foreignId('confirmed_by_user_id')->nullable()->after('confirmation_state')
                ->constrained('users')->nullOnDelete();
            $table->string('confirmed_by_role', 30)->nullable()->after('confirmed_by_user_id');
            $table->unsignedInteger('confirmation_response_seconds')->nullable()->after('confirmed_by_role');

            $table->timestamp('escalated_at')->nullable()->after('confirmation_response_seconds');
            $table->text('escalation_reason')->nullable()->after('escalated_at');
            $table->string('escalation_status', 40)->nullable()->after('escalation_reason');
            $table->timestamp('escalation_handled_at')->nullable()->after('escalation_status');
            $table->timestamp('platform_escalated_at')->nullable()->after('escalation_handled_at');

            $table->index(['status', 'confirmation_state', 'accepted_at'], 'orders_confirmation_lookup_idx');
            $table->index(['company_id', 'confirmation_state', 'escalated_at'], 'orders_company_escalation_idx');
            $table->index(['platform_escalated_at', 'confirmation_state'], 'orders_platform_escalation_idx');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_confirmation_lookup_idx');
            $table->dropIndex('orders_company_escalation_idx');
            $table->dropIndex('orders_platform_escalation_idx');
            $table->dropConstrainedForeignId('confirmed_by_user_id');
            $table->dropColumn([
                'confirmation_state',
                'confirmed_by_role',
                'confirmation_response_seconds',
                'escalated_at',
                'escalation_reason',
                'escalation_status',
                'escalation_handled_at',
                'platform_escalated_at',
            ]);
        });
    }
};
