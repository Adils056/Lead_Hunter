<?php

namespace Tests\Feature;

use App\Models\BuyingSignal;
use App\Models\Company;
use App\Models\IcpProfile;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Every dashboard number opens its list, and every lead says how it got here and why it is a lead. */
class LeadOriginTest extends TestCase
{
    use RefreshDatabase;

    protected function lead(array $over = []): Lead
    {
        $c = Company::create(['name' => 'Acme Dental', 'domain' => 'acmedental.example', 'country' => 'Pakistan', 'source_provider' => 'google_places']);
        $icp = IcpProfile::create(['name' => 'Dentists in Lahore', 'niches' => ['dentist'], 'cities' => ['Lahore'], 'is_active' => true]);

        return Lead::create($over + [
            'company_id' => $c->id, 'icp_profile_id' => $icp->id, 'full_name' => 'Dr Sam Khan', 'email' => 'sam@acmedental.example',
            'contact_status' => 'identified', 'country' => 'Pakistan', 'source_name' => 'Google Places', 'source_url' => 'https://maps.example/acme',
            'discovery_date' => now()->subDays(3), 'overall_score' => 78, 'relevant_services' => ['website_redesign'],
            'score_breakdown' => [
                'weights' => ['website_gap' => 20, 'service_fit' => 15, 'icp_match' => 10],
                'scores' => ['website_gap' => 18, 'service_fit' => 12, 'icp_match' => 0],
                'factor_reasons' => ['website_gap' => 'Site is not mobile friendly'],
            ],
            'win_reasons' => ['Runs a clinic with online bookings'],
        ]);
    }

    public function test_the_lead_page_says_how_it_got_here_and_why(): void
    {
        $lead = $this->lead();
        BuyingSignal::create(['company_id' => $lead->company_id, 'lead_id' => $lead->id, 'signal_type' => 'website_gap', 'relevant_service' => 'website_redesign', 'title' => 'Site is slow on phones',
            'evidence_text' => 'Page takes 9 seconds to load', 'confidence' => 80, 'observed_date' => now()->toDateString(), 'verification_status' => 'verified']);
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $page = $this->actingAs($user)->get(route('leads.show', $lead))->assertOk();
        $page->assertSee('How this lead got here, and why it is a lead')
            ->assertSee('Google Places')
            ->assertSee('Dentists in Lahore')
            ->assertSee('dentist')
            ->assertSee('Website gaps found')
            ->assertSee('Site is not mobile friendly')
            ->assertSee('Runs a clinic with online bookings')
            ->assertSee('Signal: Site is slow on phones')
            ->assertSee('Page takes 9 seconds to load')
            ->assertSee('https://maps.example/acme', false);
        $page->assertDontSee('Fits the target profile — 0', false); // a factor that earned nothing is not a reason
    }

    public function test_a_lead_added_by_hand_says_so(): void
    {
        $lead = $this->lead(['source_name' => null, 'source_url' => null, 'icp_profile_id' => null, 'score_breakdown' => null, 'win_reasons' => null]);
        $this->assertSame('Added by hand', \App\Support\LeadOrigin::source($lead->fresh(['company', 'leadSource'])));
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user)->get(route('leads.show', $lead))->assertOk()->assertSee('Added by hand');
    }

    public function test_the_dashboard_links_every_number_and_each_prospect_shows_its_reason(): void
    {
        $lead = $this->lead();
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $html = $this->actingAs($user)->get(route('dashboard', ['range' => '90']))->assertOk()->getContent();

        foreach ([
            route('leads.index', ['days' => 90]),
            route('leads.index', ['min_score' => \App\Support\ScoreBands::qualified(), 'days' => 90]),
            route('leads.index', ['verification' => 'verified', 'days' => 90]),
            route('crm.pipeline'),
            route('outbox.index'),
            route('outbox.index', ['tab' => 'replies']),
            route('leads.index', ['source' => 'Google Places']),
            route('leads.show', $lead) . '#lead-origin',
            route('companies.show', $lead->company),
        ] as $url) {
            $this->assertStringContainsString(e($url), $html, "the dashboard does not link to $url");
        }
        $this->assertStringContainsString('Google Places · website gaps found, fits what we sell', $html, 'each prospect shows why it is listed');
    }

    public function test_the_leads_list_filters_by_what_the_dashboard_links_to(): void
    {
        $a = $this->lead();
        $other = Company::create(['name' => 'Other Co', 'domain' => 'other.example', 'country' => 'Pakistan']);
        Lead::create(['company_id' => $other->id, 'full_name' => 'Old Lead', 'email' => 'o@other.example', 'contact_status' => 'identified', 'country' => 'Pakistan',
            'source_name' => 'CSV Bulk Importer', 'relevant_services' => ['seo']]);
        Lead::query()->where('full_name', 'Old Lead')->update(['created_at' => now()->subDays(60)]);
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->actingAs($user)->get(route('leads.index', ['source' => 'Google Places']))->assertSee('Dr Sam Khan')->assertDontSee('Old Lead');
        $this->actingAs($user)->get(route('leads.index', ['days' => 30]))->assertSee('Dr Sam Khan')->assertDontSee('Old Lead');
        $this->actingAs($user)->get(route('leads.index', ['service' => 'seo']))->assertSee('Old Lead')->assertDontSee('Dr Sam Khan');
        $this->actingAs($user)->get(route('leads.index', ['icp' => $a->icp_profile_id]))->assertSee('Dr Sam Khan')->assertDontSee('Old Lead');
    }
}
