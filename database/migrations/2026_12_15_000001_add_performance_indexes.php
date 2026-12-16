<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\QueryException;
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
        $drops = [
            ['documents', 'doc_period_division_idx', 'event_period_id'],
            ['expense_requests', 'exp_period_status_idx', 'event_period_id'],
            ['expense_requests', 'exp_period_requester_idx', 'event_period_id'],
            ['gallery_items', 'gal_period_pub_consent_idx', 'event_period_id'],
            ['event_schedules', 'sched_period_pub_start_idx', 'event_period_id'],
            ['announcements', 'ann_period_status_pub_idx', 'event_period_id'],
            ['competitions', 'comp_period_pub_start_idx', 'event_period_id'],
            ['committee_members', 'cm_period_user_active_idx', 'event_period_id'],
        ];

        foreach ($drops as [$tableName, $indexName, $fkColumn]) {
            try {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($indexName));
            } catch (QueryException $e) {
                // MySQL 8 InnoDB error 1553: composite index was bound to the FK column.
                // Add a dedicated single-column index on the FK column first, then drop the composite index.
                if (!str_contains($e->getMessage(), '1553')) {
                    throw $e;
                }
                Schema::table($tableName, function (Blueprint $table) use ($indexName, $fkColumn, $tableName) {
                    $table->index($fkColumn, $tableName.'_'.$fkColumn.'_fk_idx');
                    $table->dropIndex($indexName);
                });
            }
        }
    }
};
