<?php

namespace App\Services\Tenancy;

use App\Http\Controllers\EmailTemplateController;
use App\Models\EmailTemplate;
use App\Models\IcpProfile;
use App\Support\Tenancy\TenantContext;

/**
 * What a new business starts with, so it does not face an empty system: e-mail templates and three target profiles.
 * The profiles are switched OFF and have no city yet: the admin sets the city and the kinds of business, then switches
 * one on (the dashboard checklist says so). Safe to run again: nothing that exists is changed or duplicated.
 */
class StarterKit
{
    /** @return array{templates: int, profiles: int} what was added */
    public function apply(int $tenantId): array
    {
        return app(TenantContext::class)->run($tenantId, function () {
            $templates = EmailTemplate::count();
            EmailTemplateController::ensureStarters();
            $added = ['templates' => EmailTemplate::count() - $templates, 'profiles' => 0];

            foreach ($this->profiles() as $name => $fields) {
                $icp = IcpProfile::firstOrCreate(['name' => $name], $fields + ['is_active' => false]);
                $added['profiles'] += $icp->wasRecentlyCreated ? 1 : 0;
            }

            return $added;
        });
    }

    /** @return array<string, array> */
    public function profiles(): array
    {
        return [
            'Local businesses with weak or no websites' => [
                'description' => 'Shops, clinics, salons, gyms and similar businesses whose website fails mobile, speed or contact checks, or who have none. '
                    . 'Add your city and the kinds of business you want (for example "dentist", "gym"), then switch this profile on.',
                'business_types' => ['local_business'], 'countries' => [], 'cities' => [], 'niches' => [],
                'target_services' => ['web_redesign', 'web_dev', 'conversion_optimization', 'seo_technical'],
                'website_requirement' => 'any', 'contact_roles' => ['Owner', 'Manager'],
                'min_lead_score' => 50, 'sources' => ['overture_places', 'osm_overpass'], 'channels' => ['email'],
                'max_results_per_run' => 20, 'monthly_budget_cents' => 0, 'objective' => '4 discovery calls per month',
            ],
            'Companies hiring developers' => [
                'description' => 'Companies advertising for developers: a sign they have software work and may want outside help. Free job boards only.',
                'business_types' => [], 'countries' => [], 'keywords' => ['laravel', 'php', 'software developer', 'web developer'],
                'target_services' => ['laravel_php', 'custom_software', 'web_dev', 'api_integration'],
                'website_requirement' => 'any', 'contact_roles' => ['Founder', 'CTO', 'Head of Engineering'],
                'min_lead_score' => 45, 'sources' => ['hn_hiring', 'remoteok', 'himalayas', 'arbeitnow'], 'channels' => ['email'],
                'max_results_per_run' => 25, 'monthly_budget_cents' => 0, 'objective' => '2 discovery calls per month',
            ],
            'Public tenders for websites and software' => [
                'description' => 'Open government tenders for websites, portals and software. Pick the country, then switch on.',
                'business_types' => ['government'], 'countries' => ['United Kingdom'],
                'keywords' => ['website', 'web application', 'portal', 'software development', 'crm', 'digital service'],
                'target_services' => ['web_redesign', 'custom_software', 'erp_pos', 'api_integration'],
                'website_requirement' => 'any', 'min_lead_score' => 45,
                'sources' => ['uk_contracts_finder', 'uk_find_a_tender'], 'channels' => ['email'],
                'max_results_per_run' => 25, 'monthly_budget_cents' => 0, 'objective' => 'Respond to 2 qualified tenders per month',
            ],
        ];
    }
}
