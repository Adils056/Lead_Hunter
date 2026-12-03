<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutreachSetting extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'outreach_settings';

    protected $fillable = [
        'mode',
        'sender_name',
        'sender_email',
        'sending_domain',
        'reply_to_email',
        'allowed_countries',
        'approved_services',
        'min_lead_score',
        'min_evidence_confidence',
        'require_verified_email',
        'allow_shared_inbox',
        'allow_mx_only',
        'max_daily_sends',
        'max_sends_per_recipient',
        'sending_window_start',
        'sending_window_end',
        'sending_timezone',
        'follow_up_delay_days',
        'max_follow_ups',
        'emergency_stop',
        'emergency_stop_reason',
        'controlled_pilot_recipient',
        'activated_at',
        'activated_by',
        'cta_type',
        'booking_url',
        'contact_phone',
        'landing_url',
    ];

    public const CTA_TYPES = [
        'reply' => 'Reply to this email (default)',
        'meeting' => 'Book a meeting (booking link)',
        'call' => 'Call / WhatsApp (phone number)',
        'consultation' => 'Free consultation',
        'landing' => 'Visit a landing page',
    ];

    /** The one next step every email ends with. $auditFinding: the email opens with a website finding ("3 fixes" offer). */
    public function ctaLine(bool $auditFinding): string
    {
        $booking = $this->booking_url ?: \App\Support\Agency::get('booking_url');
        $reply = $auditFinding ? 'Want me to send the 3 fixes I would make first? No charge.' : 'Open to a short call to see if it fits? No obligation.';

        return match ($this->cta_type ?? 'reply') {
            'meeting' => $booking ? "Worth a 15-minute call? Pick a time here: {$booking}" : $reply,
            'call' => $this->contact_phone ? "Easiest is a quick call or WhatsApp: {$this->contact_phone}. Or just reply here." : $reply,
            'consultation' => 'Want a free 20-minute consultation on this? ' . ($booking ? "Book it here: {$booking}" : 'Reply "yes" and I will send two times.'),
            'landing' => $this->landing_url ? "Here is what we would change and how it works: {$this->landing_url}" : $reply,
            default => $booking ? "Worth a 15-minute call? Pick a time here: {$booking}" : $reply,
        };
    }

    /** Sender, company, and the phone number when set, so every email carries a direct contact. */
    public function signature(): string
    {
        $agency = \App\Support\Agency::all();

        return trim(implode("\n", array_filter([$agency['sender_name'], $agency['name'], $this->contact_phone])));
    }

    protected $casts = [
        'allowed_countries' => 'array',
        'approved_services' => 'array',
        'min_lead_score' => 'integer',
        'min_evidence_confidence' => 'integer',
        'require_verified_email' => 'boolean',
        'allow_shared_inbox' => 'boolean',
        'allow_mx_only' => 'boolean',
        'max_daily_sends' => 'integer',
        'max_sends_per_recipient' => 'integer',
        'follow_up_delay_days' => 'integer',
        'max_follow_ups' => 'integer',
        'emergency_stop' => 'boolean',
        'activated_at' => 'datetime',
    ];

    /** True when APP_URL points at a local address: unsubscribe/approval links in emails would not open for a prospect. */
    public static function publicUrlIsLocal(): bool
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)
            || str_ends_with($host, '.local') || str_ends_with($host, '.test') || str_ends_with($host, '.localhost')
            || preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $host) === 1;
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    /**
     * Singleton accessor for global outreach settings.
     */
    /** The daily send limit, never above what the business's plan allows (an admin cannot raise it past the plan). */
    protected function maxDailySends(): Attribute
    {
        return Attribute::get(function ($value) {
            $cap = Tenant::dailyCap($this->tenant_id);

            return $cap !== null ? min((int) $value, $cap) : (int) $value;
        });
    }

    public static function current(): self
    {
        return static::firstOrCreate([], [
            'mode' => 'dry_run',
            'sender_name' => 'LeadPilot Outreach',
            'sender_email' => 'sales@leadpilot.test',
            'sending_domain' => 'leadpilot.test',
            'reply_to_email' => 'sales@leadpilot.test',
            'allowed_countries' => ['Pakistan', 'United States', 'United Kingdom', 'Canada', 'Australia', 'Germany'],
            'approved_services' => [
                'web_redesign',
                'conversion_optimization',
                'seo_technical',
                'laravel_php',
                'custom_software',
                'web_dev',
                'ecommerce',
                'erp_pos',
                'api_integration',
                'saas_mvp',
                'mobile_app',
                'ai_automation',
                'database_optimization',
                'maintenance',
            ],
            'min_lead_score' => \App\Support\ScoreBands::qualified(),
            'min_evidence_confidence' => 65,
            'require_verified_email' => true,
            'allow_shared_inbox' => false,
            'allow_mx_only' => false,
            'max_daily_sends' => 25,
            'max_sends_per_recipient' => 2,
            'sending_window_start' => '09:00',
            'sending_window_end' => '18:00',
            'sending_timezone' => 'Asia/Karachi',
            'follow_up_delay_days' => 3,
            'max_follow_ups' => 1, // first email + 1 follow-up = max_sends_per_recipient
            'emergency_stop' => false,
        ]);
    }

    /** Autopilot first touches per day: the warm-up cap for the first `ramp.days` after going live, then the full cap. */
    public function firstTouchCap(): int
    {
        $cap = (int) config('leadpilot.autopilot.max_first_touch_per_day', 25);
        $ramp = (array) config('leadpilot.autopilot.ramp', []);
        $warming = !$this->activated_at || $this->activated_at->gt(now()->subDays((int) ($ramp['days'] ?? 0)));

        return $warming && isset($ramp['cap']) ? min($cap, (int) $ramp['cap']) : $cap;
    }

    public function isDryRun(): bool
    {
        return $this->mode === 'dry_run';
    }

    public function isControlledPilot(): bool
    {
        return $this->mode === 'controlled_pilot';
    }

    public function isLive(): bool
    {
        return $this->mode === 'live';
    }

    public function isEmergencyStopped(): bool
    {
        return (bool) $this->emergency_stop;
    }

    /**
     * Check if current time is within configured sending hours.
     */
    public function isWithinSendingWindow(): bool
    {
        $tz = $this->sending_timezone ?: 'Asia/Karachi';
        $now = Carbon::now($tz);

        // Don't send on weekends if desired, or strictly check time window
        $startTime = Carbon::createFromTimeString($this->sending_window_start, $tz);
        $endTime = Carbon::createFromTimeString($this->sending_window_end, $tz);

        return $now->between($startTime, $endTime);
    }

    /**
     * Emails one prospect can receive in a sequence: the first touch plus follow-ups, never more than
     * "Max sends per recipient" (the send-time gate blocks anything above it anyway).
     */
    public function maxTouches(): int
    {
        return max(1, min((int) config('leadpilot.outreach.max_touches', 5), 1 + (int) ($this->max_follow_ups ?? 4), (int) ($this->max_sends_per_recipient ?: 5)));
    }
}
