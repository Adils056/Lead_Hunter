<?php

namespace App\Services\Tenancy;

use App\Models\IcpProfile;
use App\Models\OutreachSetting;
use App\Services\Mail\TenantMailbox;
use App\Support\Agency;
use App\Support\OfferCatalog;
use App\Support\Tenancy\TenantContext;

/** The five things a new business does before it can start: who it is, what it sells, its mailbox, who to find, and switching sending on. */
class Onboarding
{
    /** @return array<int, array{label: string, hint: string, done: bool, url: string}> empty for the first business */
    public static function steps(): array
    {
        if (app(TenantContext::class)->isDefault()) {
            return [];
        }

        return [
            ['label' => 'Tell us who you are', 'hint' => 'Business name, sender name and website: they sign every e-mail.', 'done' => Agency::missing() === [], 'url' => route('settings.business')],
            ['label' => 'Say what you sell', 'hint' => 'Use the built-in website offers, or write your own.', 'done' => OfferCatalog::chosen() && (!OfferCatalog::isCustom() || OfferCatalog::definitions() !== []), 'url' => route('settings.offers')],
            ['label' => 'Connect your mailbox', 'hint' => 'The e-mail account you send from and read replies in, then press Test.', 'done' => app(TenantMailbox::class)->isReady(), 'url' => route('settings.mailbox')],
            ['label' => 'Choose who to find', 'hint' => 'Open a target profile, add your city and kinds of business, and switch it on.', 'done' => IcpProfile::where('is_active', true)->exists(), 'url' => route('hunting.index')],
            ['label' => 'Switch sending on', 'hint' => 'You start in dry-run: nothing is e-mailed until you go live in Outreach Engine.', 'done' => OutreachSetting::current()->isLive(), 'url' => route('settings.outreach-automation')],
        ];
    }

    public static function complete(): bool
    {
        return collect(self::steps())->every(fn ($s) => $s['done']);
    }
}
