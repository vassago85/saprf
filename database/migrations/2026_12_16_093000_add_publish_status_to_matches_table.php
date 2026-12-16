<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Publish approval workflow for MD-created matches.
 *
 * Every freshly-created match starts as `publish_status = not_submitted`
 * while it is still in `status = draft`. Pressing "Request to publish"
 * stamps `publish_status = pending` and freezes the submitter/time. An
 * ExCo approver flips it to `approved` + bumps `status` to `open`; a
 * reject goes back to `rejected` with a reason the MD can read and fix.
 *
 * Grandfathering: matches already past draft (open/closed/completed/
 * cancelled) are marked `approved` so they don't look stuck in the new
 * queue, and don't trigger notifications on first deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->string('publish_status', 20)
                ->default('not_submitted')
                ->after('published')
                ->index();

            $table->foreignId('publish_requested_by')
                ->nullable()
                ->after('publish_status')
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('publish_requested_at')
                ->nullable()
                ->after('publish_requested_by');

            $table->foreignId('publish_decided_by')
                ->nullable()
                ->after('publish_requested_at')
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('publish_decided_at')
                ->nullable()
                ->after('publish_decided_by');

            $table->text('publish_rejection_reason')
                ->nullable()
                ->after('publish_decided_at');
        });

        // Backfill: anything already past draft is implicitly approved so
        // it does not resurface in the new ExCo queue. Leave drafts as
        // not_submitted so MDs can submit them through the new flow.
        DB::table('matches')
            ->whereIn('status', ['open', 'closed', 'completed', 'cancelled'])
            ->update([
                'publish_status' => 'approved',
                'publish_decided_at' => DB::raw('COALESCE(updated_at, created_at)'),
            ]);
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropForeign(['publish_requested_by']);
            $table->dropForeign(['publish_decided_by']);
            $table->dropColumn([
                'publish_status',
                'publish_requested_by',
                'publish_requested_at',
                'publish_decided_by',
                'publish_decided_at',
                'publish_rejection_reason',
            ]);
        });
    }
};
