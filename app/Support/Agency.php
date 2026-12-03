<?php

namespace App\Support;

use App\Models\OutreachSetting;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;

/**
 * Who is writing: the business's name, the sender's name, its website and booking link, as they appear in e-mails,
 * reports, WhatsApp texts and automatic answers.
 * - The first business (Eziline): its Business profile if filled in, else the install's own .env values, as before.
 * - Every other business: only its own profile. It never falls back to Eziline's name or links.
 */
class Agency
{
    public const FIELDS = ['name', 'sender_name', 'website', 'booking_url'];

    /** @return array{name: string, sender_name: string, website: string, booking_url: ?string} */
    public static function all(): array
    {
        return ['name' => self::get('name'), 'sender_name' => self::get('sender_name'), 'website' => self::get('website'), 'booking_url' => self::get('booking_url') ?: null];
    }

    public static function get(string $key): string
    {
        $ctx = app(TenantContext::class);
        $id = $ctx->id() ?: $ctx->defaultId();
        $identity = Tenant::identity($id);
        $own = trim((string) ($identity['profile'][$key] ?? ''));

        if ($ctx->isDefault()) {
            return $own !== '' ? $own : trim((string) config("leadpilot.agency.{$key}"));
        }

        return match ($key) {
            'name' => $own !== '' ? $own : $identity['name'],
            'booking_url' => trim((string) OutreachSetting::current()->booking_url),
            default => $own,
        };
    }

    /** What is still missing before this business can write in its own name (always complete for the first business). */
    public static function missing(): array
    {
        if (app(TenantContext::class)->isDefault()) {
            return [];
        }

        return array_values(array_filter(['name' => 'business name', 'sender_name' => 'sender name', 'website' => 'website'], fn ($label, $key) => self::get($key) === '', ARRAY_FILTER_USE_BOTH));
    }
}
