<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SaaS, phase 1: every business is a tenant and its rows carry tenant_id. Everything that exists today belongs to
 * tenant 1 (Eziline). Shared caches and catalogues (e-mail verification results, lead sources, roles, provider
 * health, heartbeats, webhooks) stay global.
 */
return new class extends Migration
{
    public const TABLES = [
        'ai_providers', 'approval_events', 'approval_requests', 'audit_logs', 'auto_replies', 'autonomy_policies',
        'buying_signals', 'campaigns', 'campaign_recipients', 'companies', 'consent_records', 'data_provenance', 'deals',
        'discovery_runs', 'email_logs', 'email_templates', 'enrichment_records', 'icp_profiles', 'inbound_replies',
        'incidents', 'integrations', 'integration_sync_logs', 'leads', 'lead_scores', 'mailbox_cursors', 'meetings',
        'notification_deliveries', 'outreach_settings', 'proposal_drafts', 'radar_items', 'scoring_settings',
        'search_arms', 'spend_budgets', 'suppressions', 'tasks', 'usage_logs', 'users', 'website_audits',
        'website_reports', 'whatsapp_inbound_messages', 'whatsapp_messages', 'whatsapp_replies', 'whatsapp_templates',
        'workflow_controls',
    ];

    /** Unique keys that were global and are per tenant now: [table, old columns, new columns]. */
    public const UNIQUES = [
        ['integrations', ['provider'], ['tenant_id', 'provider']],
        ['autonomy_policies', ['action'], ['tenant_id', 'action']],
        ['workflow_controls', ['workflow'], ['tenant_id', 'workflow']],
        ['icp_profiles', ['auto_key'], ['tenant_id', 'auto_key']],
        ['radar_items', ['platform', 'external_id'], ['tenant_id', 'platform', 'external_id']],
        ['spend_budgets', ['scope', 'scope_ref', 'period'], ['tenant_id', 'scope', 'scope_ref', 'period']],
        ['email_templates', ['slug'], ['tenant_id', 'slug']],
        ['mailbox_cursors', ['mailbox'], ['tenant_id', 'mailbox']],
        ['auto_replies', ['channel', 'source_id'], ['tenant_id', 'channel', 'source_id']],
    ];

    public function up(): void
    {
        // MySQL cannot roll back schema changes, so every step can be repeated after a failure part-way
        if (!Schema::hasTable('tenants')) {
            Schema::create('tenants', function (Blueprint $t) {
                $t->id();
                $t->string('name');
                $t->string('slug', 80)->unique();
                $t->string('status', 20)->default('active')->index(); // active, trial, suspended
                $t->string('plan', 40)->default('internal');
                $t->json('limits')->nullable();                       // e.g. {"emails_per_day": 25, "users": 3}
                $t->string('owner_email')->nullable();
                $t->timestamp('trial_ends_at')->nullable();
                $t->timestamp('paid_until')->nullable();
                $t->text('notes')->nullable();
                $t->timestamps();
            });
        }
        DB::table('tenants')->insertOrIgnore(['id' => 1, 'name' => 'Eziline', 'slug' => 'eziline', 'status' => 'active', 'plan' => 'internal',
            'created_at' => now(), 'updated_at' => now()]);

        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table) || Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) {
                $t->unsignedBigInteger('tenant_id')->nullable()->after('id')->index();
            });
        }
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
                DB::table($table)->whereNull('tenant_id')->update(['tenant_id' => 1]); // everything that exists today is Eziline's
            }
        }

        if (!Schema::hasColumn('users', 'is_super_admin')) {
            Schema::table('users', function (Blueprint $t) {
                $t->boolean('is_super_admin')->default(false)->after('role');
            });
        }
        // the owner (first admin) runs the SaaS
        if ($owner = DB::table('users')->where('role', 'admin')->orderBy('id')->value('id')) {
            DB::table('users')->where('id', $owner)->update(['is_super_admin' => true]);
        }

        foreach (self::UNIQUES as [$table, $old, $new]) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $oldName = $table . '_' . implode('_', $old) . '_unique';
            $newName = $table . '_' . implode('_', $new) . '_unique';
            Schema::table($table, function (Blueprint $t) use ($table, $old, $new, $oldName, $newName) {
                if (Schema::hasIndex($table, $oldName)) {
                    $t->dropUnique($old);
                }
                if (!Schema::hasIndex($table, $newName)) {
                    $t->unique($new);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::UNIQUES as [$table, $old, $new]) {
            if (Schema::hasTable($table)) {
                Schema::table($table, function (Blueprint $t) use ($old, $new) {
                    $t->dropUnique($new);
                    $t->unique($old);
                });
            }
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('is_super_admin'));
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropIndex(['tenant_id']);
                    $t->dropColumn('tenant_id');
                });
            }
        }
        Schema::dropIfExists('tenants');
    }
};
