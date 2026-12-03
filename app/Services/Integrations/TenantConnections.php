<?php

namespace App\Services\Integrations;

use App\Models\Integration;
use App\Services\Outreach\WhatsappInbox;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;

/**
 * The accounts a business connects for itself: its Calendly (bookings become meetings) and its WhatsApp number through the
 * EZIMK gateway (answers to people who write first). The first business keeps the install's own keys from .env; every other
 * business connects its own, stored encrypted in the `integrations` table, and is never given the install's.
 */
class TenantConnections
{
    public const CALENDLY = 'calendly';
    public const WHATSAPP = 'whatsapp';

    public function __construct(protected TenantContext $tenants)
    {
    }

    public function usesInstallAccounts(): bool
    {
        return $this->tenants->isDefault();
    }

    public function row(string $provider): ?Integration
    {
        return $this->usesInstallAccounts() ? null : Integration::where('provider', $provider)->first();
    }

    protected function creds(string $provider): array
    {
        $i = $this->row($provider);

        return $i && $i->is_active ? array_merge($i->settings ?? [], $i->getDecryptedCredentials()) : [];
    }

    // ---- Calendly

    /** The Calendly token to use now, or null: the install's own (first business) or this business's verified one. */
    public function calendlyToken(): ?string
    {
        if ($this->usesInstallAccounts()) {
            return trim((string) config('leadpilot.calendly.token')) ?: null;
        }
        $i = $this->row(self::CALENDLY);

        return $i && $i->is_active && $i->status === 'verified' ? (trim((string) ($this->creds(self::CALENDLY)['token'] ?? '')) ?: null) : null;
    }

    // ---- WhatsApp (EZIMK)

    /** @return array{url: string, appkey: string, authkey: string}|null */
    public function whatsapp(): ?array
    {
        $url = (string) config('leadpilot.whatsapp.ezimk.url');
        $c = $this->usesInstallAccounts()
            ? ['appkey' => config('leadpilot.whatsapp.ezimk.appkey'), 'authkey' => config('leadpilot.whatsapp.ezimk.authkey')]
            : $this->creds(self::WHATSAPP);

        return $url !== '' && !empty($c['appkey']) && !empty($c['authkey']) ? ['url' => $url, 'appkey' => (string) $c['appkey'], 'authkey' => (string) $c['authkey']] : null;
    }

    /** The number people are invited to write to (digits), or null. */
    public function chatNumber(): ?string
    {
        $n = preg_replace('/\D/', '', $this->usesInstallAccounts() ? (string) config('leadpilot.whatsapp.chat_number') : (string) ($this->creds(self::WHATSAPP)['chat_number'] ?? ''));

        return strlen($n) >= 8 ? $n : null;
    }

    /** The secret part of this business's webhook URL. */
    public function webhookToken(): string
    {
        return $this->usesInstallAccounts() ? WhatsappInbox::token() : (string) ($this->creds(self::WHATSAPP)['webhook_token'] ?? '');
    }

    /**
     * Whose WhatsApp webhook a token belongs to: the first business's (the install token) or a business that connected its own.
     * A visitor is not logged in, so the token alone decides which business the incoming message is read for.
     */
    public static function tenantForWebhook(string $token): ?int
    {
        $default = app(TenantContext::class)->defaultId();
        if (hash_equals(WhatsappInbox::token(), $token)) {
            return $default;
        }
        $hash = hash('sha256', $token);
        foreach (Integration::withoutGlobalScope('tenant')->where('provider', self::WHATSAPP)->where('is_active', true)->get() as $i) {
            if (isset($i->settings['webhook_hash']) && hash_equals((string) $i->settings['webhook_hash'], $hash)) {
                return (int) $i->tenant_id;
            }
        }

        return null;
    }

    /** Is this EZIMK app key already in use (by the install or by any business)? Two businesses must never share a number. */
    public static function appkeyTaken(string $appkey, ?int $exceptTenant = null): bool
    {
        if (hash_equals((string) config('leadpilot.whatsapp.ezimk.appkey'), $appkey) && $appkey !== '') {
            return true;
        }
        foreach (Integration::withoutGlobalScope('tenant')->where('provider', self::WHATSAPP)->get() as $i) {
            if ($i->tenant_id !== $exceptTenant && hash_equals((string) ($i->getDecryptedCredentials()['appkey'] ?? ''), $appkey)) {
                return true;
            }
        }

        return false;
    }

    public static function newWebhookToken(): string
    {
        return Str::random(40);
    }
}
