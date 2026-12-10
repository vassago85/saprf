<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public Match Director Cost Survey — one row per draft or submission.
 *
 * - `draft_token_hash` is the SHA-256 of an opaque token stored in a
 *   httpOnly cookie on the respondent's browser. The server never keeps
 *   the raw token, so no cross-session identification is possible.
 * - `submission_uuid` is the client-minted idempotency key. Double-tap
 *   or network retries collapse to the same row.
 * - `answers` is the raw payload as entered. `results` is the server-
 *   recomputed totals + scenario; the brief insists on "store the
 *   original answers alongside the calculated results".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_director_cost_survey_responses', function (Blueprint $table) {
            $table->id();
            $table->uuid('submission_uuid')->nullable()->unique();
            $table->string('draft_token_hash', 64)->nullable()->unique();
            $table->string('respondent_name', 180)->nullable();
            $table->string('organisation', 180)->nullable();
            $table->string('disciplines', 16)->default('CF'); // CF | PR22 | both
            $table->string('status', 16)->default('draft');   // draft | submitted
            $table->json('answers');
            $table->json('results')->nullable();
            $table->json('issues')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'submitted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_director_cost_survey_responses');
    }
};
