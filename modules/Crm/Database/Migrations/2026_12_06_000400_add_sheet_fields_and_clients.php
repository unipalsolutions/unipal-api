<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The rest of the BD pipeline sheet's columns, so the team can stop using it.
        Schema::table('leads', function (Blueprint $table) {
            $table->string('legacy_ref')->nullable()->after('number');
            $table->string('source_detail')->nullable()->after('source');
            $table->boolean('is_vic')->default(false)->after('organization_name');
            $table->string('preferred_language', 20)->nullable()->after('contact_name');
            $table->string('client_group')->nullable()->after('client_type');
            $table->string('referral_partner')->nullable()->after('client_group');
            $table->unsignedSmallInteger('meetings_count')->default(0)->after('referral_partner');
            $table->boolean('minutes_published')->default(false)->after('meetings_count');
            $table->date('meeting_held_on')->nullable()->after('minutes_published');
            $table->date('proposal_sent_on')->nullable()->after('meeting_held_on');

            $table->unique(['company_id', 'legacy_ref']);
            $table->index(['company_id', 'owner_id']);
        });

        Schema::table('lead_activities', function (Blueprint $table) {
            $table->string('legacy_ref')->nullable()->after('id');
            $table->string('next_step')->nullable()->after('notes');
            $table->index('occurred_at');
        });

        // The sheet's Client Master: won leads and existing clients, with their document expiry dates.
        Schema::create('clients', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('legacy_ref')->nullable();
            $table->foreignUlid('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->boolean('is_vic')->default(false);
            $table->string('contact_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('trade_licence_no')->nullable();
            $table->date('trade_licence_expires_on')->nullable();
            $table->date('passport_expires_on')->nullable();
            $table->date('emirates_id_expires_on')->nullable();
            $table->json('services')->nullable();
            $table->date('engagement_started_on')->nullable();
            // How the firm reaches the client's portals. Never a password: a password-manager entry name at most.
            $table->string('access_method')->nullable();
            $table->string('risk_tier', 20)->nullable();
            $table->string('client_group')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'legacy_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clients');
        Schema::table('lead_activities', function (Blueprint $table) {
            $table->dropIndex(['occurred_at']);
            $table->dropColumn(['legacy_ref', 'next_step']);
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'legacy_ref']);
            $table->dropIndex(['company_id', 'owner_id']);
            $table->dropColumn([
                'legacy_ref', 'source_detail', 'is_vic', 'preferred_language', 'client_group', 'referral_partner',
                'meetings_count', 'minutes_published', 'meeting_held_on', 'proposal_sent_on',
            ]);
        });
    }
};
