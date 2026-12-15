<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('committee_members', function (Blueprint $table) {
            $table->index(['event_period_id', 'user_id', 'is_active'], 'cm_period_user_active_idx');
        });
        Schema::table('competitions', function (Blueprint $table) {
            $table->index(['event_period_id', 'is_published', 'starts_at'], 'comp_period_pub_start_idx');
        });
        Schema::table('announcements', function (Blueprint $table) {
            $table->index(['event_period_id', 'status', 'published_at'], 'ann_period_status_pub_idx');
        });
        Schema::table('event_schedules', function (Blueprint $table) {
            $table->index(['event_period_id', 'is_public', 'starts_at'], 'sched_period_pub_start_idx');
        });
        Schema::table('gallery_items', function (Blueprint $table) {
            $table->index(['event_period_id', 'is_published', 'consent_confirmed'], 'gal_period_pub_consent_idx');
        });
        Schema::table('expense_requests', function (Blueprint $table) {
            $table->index(['event_period_id', 'status'], 'exp_period_status_idx');
            $table->index(['event_period_id', 'requested_by'], 'exp_period_requester_idx');
        });
        Schema::table('documents', function (Blueprint $table) {
            $table->index(['event_period_id', 'division_id'], 'doc_period_division_idx');
        });
    }

    public function down(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->dropIndex('doc_period_division_idx'));
        Schema::table('expense_requests', function (Blueprint $table) {
            $table->dropIndex('exp_period_status_idx');
            $table->dropIndex('exp_period_requester_idx');
        });
        Schema::table('gallery_items', fn (Blueprint $table) => $table->dropIndex('gal_period_pub_consent_idx'));
        Schema::table('event_schedules', fn (Blueprint $table) => $table->dropIndex('sched_period_pub_start_idx'));
        Schema::table('announcements', fn (Blueprint $table) => $table->dropIndex('ann_period_status_pub_idx'));
        Schema::table('competitions', fn (Blueprint $table) => $table->dropIndex('comp_period_pub_start_idx'));
        Schema::table('committee_members', fn (Blueprint $table) => $table->dropIndex('cm_period_user_active_idx'));
    }
};
