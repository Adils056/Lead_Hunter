<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A business that uses LeadPilot. Its data is kept apart from every other tenant's (see BelongsToTenant).
 * Billing is manual for now: the super admin sets the plan and status.
 */
class Tenant extends Model
{
    public const STATUSES = ['active', 'trial', 'suspended'];

    /**
     * Every table whose rows belong to one business (they have a tenant_id). Removing a business deletes exactly these.
     * A test checks that every model using BelongsToTenant is listed here.
     */
    public const OWNED_TABLES = [
        'ai_providers', 'approval_events', 'approval_requests', 'audit_logs', 'auto_replies', 'autonomy_policies',
        'buying_signals', 'campaigns', 'campaign_recipients', 'companies', 'consent_records', 'data_provenance', 'deals',
        'discovery_runs', 'email_logs', 'email_templates', 'enrichment_records', 'icp_profiles', 'inbound_replies',
        'incidents', 'integrations', 'integration_sync_logs', 'leads', 'lead_scores', 'mailbox_cursors', 'meetings',
        'notification_deliveries', 'outreach_settings', 'proposal_drafts', 'radar_items', 'scoring_settings',
        'search_arms', 'spend_budgets', 'suppressions', 'tasks', 'usage_logs', 'users', 'website_audits',
        'website_reports', 'whatsapp_inbound_messages', 'whatsapp_messages', 'whatsapp_replies', 'whatsapp_templates',
        'workflow_controls', 'offers',
    ];

    protected $fillable = ['name', 'slug', 'status', 'plan', 'limits', 'profile', 'owner_email', 'trial_ends_at', 'paid_until', 'notes'];

    protected $casts = [
        'limits' => 'array',
        'profile' => 'array',
        'trial_ends_at' => 'datetime',
        'paid_until' => 'datetime',
    ];

    /** @var array<int, ?int> per-request memo of each business's e-mails-per-day cap */
    protected static array $dailyCaps = [];

    /** @var array<int, array{name: string, profile: array}> per-request memo of each business's name and identity */
    protected static array $profiles = [];

    /** @return array{name: string, profile: array} */
    public static function identity(?int $tenantId): array
    {
        if (!$tenantId) {
            return ['name' => '', 'profile' => []];
        }
        if (!isset(static::$profiles[$tenantId])) {
            $t = static::find($tenantId);
            static::$profiles[$tenantId] = ['name' => (string) $t?->name, 'profile' => (array) ($t?->profile ?? [])];
        }

        return static::$profiles[$tenantId];
    }

    protected static function booted(): void
    {
        static::saved(function () {
            static::$dailyCaps = [];
            static::$profiles = [];
        });
        static::deleted(function () {
            static::$dailyCaps = [];
            static::$profiles = [];
        });
    }

    /** The plan's e-mails-per-day cap for a business, or null when it has none (the first business, or no limit set). */
    public static function dailyCap(?int $tenantId): ?int
    {
        if (!$tenantId || $tenantId === max(1, (int) config('tenancy.default_id', 1))) {
            return null;
        }

        if (!array_key_exists($tenantId, static::$dailyCaps)) {
            $cap = static::find($tenantId)?->limits['emails_per_day'] ?? null;
            static::$dailyCaps[$tenantId] = $cap ? (int) $cap : null;
        }

        return static::$dailyCaps[$tenantId];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function isUsable(): bool
    {
        return in_array($this->status, ['active', 'trial'], true);
    }

    /**
     * Tenants whose automatic work (discovery, sending, replies) runs on the schedule. Read when the schedule is
     * built, so it must not fail before the tenants table exists (fresh install, tests): then only the default runs.
     *
     * @return int[]
     */
    public static function scheduledIds(): array
    {
        $default = max(1, (int) config('tenancy.default_id', 1));
        try {
            $ids = static::query()->whereIn('status', ['active', 'trial'])->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        } catch (\Throwable) {
            return [$default];
        }

        return $ids ?: [$default];
    }
}
