<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\IcpProfile;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\OutreachSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sales\AutoReplier;
use App\Services\Sales\ConversionAssistantService;
use App\Support\OfferCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A business that does not sell websites writes its own offers; the first business keeps the built-in ones. */
class CustomOffersTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $acme;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->acme = Tenant::create(['name' => 'Acme Books', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter',
            'profile' => ['name' => 'Acme Books', 'sender_name' => 'Ann', 'website' => 'https://acme.test']]);
        $this->admin = new User(['name' => 'Ann', 'email' => 'ann@acme.test', 'password' => 'secret-pass-1', 'role' => 'admin', 'is_active' => true]);
        $this->admin->tenant_id = $this->acme->id;
        $this->admin->save();
    }

    protected function as(int $tenantId, callable $fn): mixed
    {
        return app(TenantContext::class)->run($tenantId, $fn);
    }

    protected function chooseCustom(): void
    {
        $this->actingAs($this->admin)->post('/settings/offers/mode', ['mode' => 'custom'])->assertRedirect();
        $this->actingAs($this->admin)->post('/settings/offers', ['label' => 'Monthly bookkeeping', 'pitch' => 'keeping your accounts up to date so tax time is calm.',
            'industries' => 'restaurant, cafe'])->assertRedirect();
    }

    protected function lead(string $industry, ?string $city = 'Lahore'): Lead
    {
        return $this->as($this->acme->id, function () use ($industry, $city) {
            $c = Company::create(['name' => 'Karim Kitchen', 'domain' => 'karimkitchen.example', 'country' => 'Pakistan', 'city' => $city, 'industry' => $industry]);

            return Lead::create(['company_id' => $c->id, 'first_name' => 'Karim', 'full_name' => 'Karim Shah', 'email' => 'karim@karimkitchen.example', 'contact_status' => 'identified']);
        });
    }

    public function test_a_new_business_uses_the_built_in_offers_until_it_chooses_and_the_first_business_cannot_change_them(): void
    {
        $this->assertSame('web', $this->as($this->acme->id, fn () => OfferCatalog::mode()));
        $this->assertFalse($this->as($this->acme->id, fn () => OfferCatalog::chosen()), 'a new business is asked to choose');
        $this->assertArrayHasKey('web_redesign', $this->as($this->acme->id, fn () => OfferCatalog::definitions()));

        $this->actingAs($this->admin)->get('/settings/offers')->assertOk()->assertSee('I sell something else');
        $first = $this->as(1, fn () => User::factory()->create(['role' => 'admin', 'is_active' => true])); // a user of the first business
        $this->actingAs($first)->get('/settings/offers')->assertNotFound();
        $this->actingAs($first)->post('/settings/offers/mode', ['mode' => 'custom'])->assertNotFound();
        $this->assertSame('web', $this->as(1, fn () => OfferCatalog::mode()));
    }

    public function test_an_admin_writes_offers_and_only_an_admin_can(): void
    {
        $this->chooseCustom();
        $offer = $this->as($this->acme->id, fn () => Offer::firstOrFail());
        $this->assertSame('custom_monthly_bookkeeping', $offer->slug);
        $this->assertSame('keeping your accounts up to date so tax time is calm', $offer->pitch, 'it finishes a sentence: no full stop');
        $this->assertSame(['restaurant', 'cafe'], $offer->industries);
        $this->assertSame($this->acme->id, $offer->tenant_id);

        $defs = $this->as($this->acme->id, fn () => OfferCatalog::definitions());
        $this->assertSame(['custom_monthly_bookkeeping'], array_keys($defs));
        $this->assertContains('profile_match', $defs['custom_monthly_bookkeeping']['triggers']);
        $this->assertSame(['custom_monthly_bookkeeping'], $this->as($this->acme->id, fn () => OutreachSetting::current()->approved_services), 'its own offers are approved for sending');

        $this->actingAs($this->admin)->post('/settings/offers', ['label' => 'Spam', 'pitch' => 'see https://evil.test now'])->assertSessionHasErrors('pitch');
        $this->actingAs($this->admin)->post('/settings/offers', ['label' => 'Spam', 'pitch' => 'mail me at a@b.test please'])->assertSessionHasErrors('pitch');

        $user = new User(['name' => 'Sara', 'email' => 'sara@acme.test', 'password' => 'secret-pass-1', 'role' => 'sales', 'is_active' => true]);
        $user->tenant_id = $this->acme->id;
        $user->save();
        $this->actingAs($user)->get('/settings/offers')->assertForbidden();
        $this->actingAs($user)->post('/settings/offers', ['label' => 'X', 'pitch' => 'something useful'])->assertForbidden();

        // one business's offers are invisible to another
        $this->assertSame([], $this->as(1, fn () => Offer::pluck('slug')->all()));

        // switch off, edit, remove
        $this->actingAs($this->admin)->put("/settings/offers/{$offer->id}", ['toggle' => 1])->assertRedirect();
        $this->assertSame([], $this->as($this->acme->id, fn () => OfferCatalog::definitions()));
        $this->actingAs($this->admin)->put("/settings/offers/{$offer->id}", ['toggle' => 1])->assertRedirect();
        $this->actingAs($this->admin)->put("/settings/offers/{$offer->id}", ['label' => 'Bookkeeping', 'pitch' => 'tidy accounts', 'industries' => '', 'triggers' => ['business_launch']])->assertRedirect();
        $this->assertSame(['profile_match', 'business_launch'], $this->as($this->acme->id, fn () => OfferCatalog::definitions())['custom_monthly_bookkeeping']['triggers']);
        $this->actingAs($this->admin)->delete("/settings/offers/{$offer->id}")->assertRedirect();
        $this->assertSame(0, $this->as($this->acme->id, fn () => Offer::count()));
    }

    public function test_the_first_email_is_about_what_they_sell_and_who_the_prospect_is_with_no_website_talk(): void
    {
        $this->chooseCustom();
        $lead = $this->lead('restaurant');
        $r = $this->as($this->acme->id, fn () => app(ConversionAssistantService::class)->draftFirstEmail($lead->fresh(), false));

        $this->assertTrue($r['ok'], json_encode($r));
        $body = $r['draft']['body'];
        $this->assertStringContainsString('Karim Kitchen is listed as a restaurant in Lahore', $body);
        $this->assertStringContainsString('We help businesses like yours with keeping your accounts up to date so tax time is calm', $body);
        $this->assertStringContainsString('Ann', $body);
        $this->assertStringContainsString('Acme Books', $body);
        $this->assertStringNotContainsString('Eziline', $body);
        $this->assertStringNotContainsStringIgnoringCase('website', $body);
        $this->assertStringNotContainsStringIgnoringCase('report', $body);
        $this->assertSame('Quick idea for Karim Kitchen', $r['draft']['subject']);
        $this->assertSame('directory_listing', $r['facts_used'][0]['source']);
        $this->assertNull($this->as($this->acme->id, fn () => app(ConversionAssistantService::class)->reportLine($lead->fresh())), 'the free website report is a web agency offer');
    }

    public function test_no_email_when_no_offer_fits_the_prospect_or_its_kind_is_unknown(): void
    {
        $this->chooseCustom(); // fits restaurants and cafes only
        $dentist = $this->lead('dental clinic');
        $r = $this->as($this->acme->id, fn () => app(ConversionAssistantService::class)->draftFirstEmail($dentist->fresh(), false));
        $this->assertFalse($r['ok'], 'no offer fits a dental clinic: no honest first line and offer');

        $this->actingAs($this->admin)->post('/settings/offers', ['label' => 'Anything', 'pitch' => 'a free first month'])->assertRedirect(); // fits every kind
        $this->assertTrue($this->as($this->acme->id, fn () => app(ConversionAssistantService::class)->draftFirstEmail($dentist->fresh(), false))['ok']);

        $unknown = $this->as($this->acme->id, function () {
            $c = Company::create(['name' => 'Mystery Co', 'domain' => 'mystery.example', 'country' => 'Pakistan']);

            return Lead::create(['company_id' => $c->id, 'first_name' => 'Mo', 'full_name' => 'Mo X', 'email' => 'mo@mystery.example', 'contact_status' => 'identified']);
        });
        $this->assertFalse($this->as($this->acme->id, fn () => app(ConversionAssistantService::class)->draftFirstEmail($unknown->fresh(), false))['ok'], 'nothing is claimed about a business whose kind is not on record');
    }

    public function test_the_first_business_is_unchanged_even_if_its_profile_says_custom(): void
    {
        Tenant::find(1)->update(['profile' => ['offers_mode' => 'custom']]);
        $this->assertSame('web', $this->as(1, fn () => OfferCatalog::mode()));
        $this->assertArrayHasKey('web_redesign', $this->as(1, fn () => OfferCatalog::definitions()));
        $this->assertSame('a web design and digital marketing agency', $this->as(1, fn () => OfferCatalog::describe()));
    }

    public function test_automatic_answers_do_not_talk_about_a_website_report_for_a_business_with_its_own_offers(): void
    {
        $this->chooseCustom();
        $lead = $this->lead('restaurant');
        $reply = $this->as($this->acme->id, fn () => app(AutoReplier::class)->template('email', $lead->fresh(), 'please send more details', '', false));
        $this->assertStringNotContainsString('website report', $reply);
        $this->assertStringNotContainsString('report', $reply);
        $this->assertStringContainsString('how it works', $reply);
        $this->assertStringContainsString('a business that offers Monthly bookkeeping', $this->as($this->acme->id, fn () => OfferCatalog::describe()));

        // and the built-in wording is unchanged for the first business
        $first = $this->as(1, fn () => app(AutoReplier::class)->template('email', $lead->fresh(), 'please send more details', '', false));
        $this->assertStringContainsString('the report', $first);
    }

    public function test_switching_back_restores_the_built_in_offers_and_target_profiles_stay_valid(): void
    {
        $this->as($this->acme->id, fn () => IcpProfile::create(['name' => 'Cafes', 'target_services' => ['web_redesign'], 'is_active' => false]));
        $this->chooseCustom();
        $this->assertSame(['custom_monthly_bookkeeping'], $this->as($this->acme->id, fn () => IcpProfile::first()->target_services), 'a profile naming built-in offers is repaired');

        $this->actingAs($this->admin)->post('/settings/offers/mode', ['mode' => 'web'])->assertRedirect();
        $this->assertSame('web', $this->as($this->acme->id, fn () => OfferCatalog::mode()));
        $this->assertContains('web_redesign', $this->as($this->acme->id, fn () => OutreachSetting::current()->approved_services));
        $this->assertNotContains('custom_monthly_bookkeeping', $this->as($this->acme->id, fn () => IcpProfile::first()->target_services));
        $this->assertSame(1, $this->as($this->acme->id, fn () => Offer::count()), 'the offers are kept in case it switches again');
    }

    public function test_a_typical_prospect_of_a_business_with_its_own_offers_can_reach_the_sending_threshold(): void
    {
        $this->chooseCustom();
        $score = $this->as($this->acme->id, function () {
            $icp = IcpProfile::create(['name' => 'Restaurants', 'is_active' => true, 'countries' => ['Pakistan'], 'cities' => ['Lahore'], 'niches' => ['restaurant'],
                'industries' => ['Restaurant'], 'contact_roles' => ['Owner'], 'sources' => ['overture_places']]);
            $c = Company::create(['name' => 'Karim Kitchen', 'domain' => 'karim.example', 'website' => 'https://karim.example', 'country' => 'Pakistan', 'city' => 'Lahore',
                'industry' => 'Restaurant', 'public_phone' => '+92300111', 'source_provider' => 'overture_places', 'external_id' => 'x1', 'discovery_date' => now()]);
            $lead = Lead::create(['company_id' => $c->id, 'icp_profile_id' => $icp->id, 'first_name' => 'Karim', 'full_name' => 'Karim Shah', 'job_title' => 'Owner',
                'email' => 'karim@karim.example', 'contact_status' => 'identified', 'email_verification_status' => 'verified', 'country' => 'Pakistan', 'industry' => 'Restaurant', 'phone' => '+92300111']);

            return app(\App\Services\LeadScoringService::class)->evaluateLead($lead)->overall_score;
        });
        // with the built-in weights the same prospect scored 45, below the 65 needed: nothing would ever have been sent
        $this->assertGreaterThanOrEqual(65, $score);

        // going back to the built-in offers removes the preset; a hand-tuned set would be left alone
        $this->actingAs($this->admin)->post('/settings/offers/mode', ['mode' => 'web'])->assertRedirect();
        $this->assertSame(0, \App\Models\ScoringSetting::withoutGlobalScope('tenant')->where('tenant_id', $this->acme->id)->count());
        $this->assertSame(12, $this->as($this->acme->id, fn () => \App\Models\ScoringSetting::effective()['weights']['website_gap']));
    }

    public function test_scoring_weights_and_autonomy_policies_are_never_shared_between_businesses_in_one_process(): void
    {
        $other = Tenant::create(['name' => 'Other Co', 'slug' => 'other', 'status' => 'active', 'plan' => 'starter']);
        $policy = app(\App\Services\Autopilot\AutonomyPolicyService::class);

        // the scheduler and the queue worker serve every business from one process: the first one read must not leak
        $this->as(1, fn () => $policy->set('reply.auto_respond', 'automatic'));
        $this->assertTrue($this->as(1, fn () => $policy->isAutomatic('reply.auto_respond')));
        $this->assertFalse($this->as($other->id, fn () => $policy->isAutomatic('reply.auto_respond')), "Eziline's automatic answers do not switch on for another business");
        $this->as($other->id, fn () => $policy->set('reply.auto_respond', 'prohibited'));
        $this->assertTrue($this->as(1, fn () => $policy->isAutomatic('reply.auto_respond')));
        $this->assertTrue($this->as($other->id, fn () => $policy->isProhibited('reply.auto_respond')));

        $this->as(1, fn () => \App\Models\ScoringSetting::create(['weights' => ['icp_match' => 40], 'thresholds' => ['qualified' => 50]]));
        $this->assertSame(40, $this->as(1, fn () => \App\Models\ScoringSetting::effective()['weights']['icp_match']));
        $this->assertSame(10, $this->as($other->id, fn () => \App\Models\ScoringSetting::effective()['weights']['icp_match']), 'the built-in weight, not Eziline\'s');
        $this->assertSame(50, $this->as(1, fn () => \App\Models\ScoringSetting::effective()['thresholds']['qualified']));
        $this->assertSame(65, $this->as($other->id, fn () => \App\Models\ScoringSetting::effective()['thresholds']['qualified']));
    }
}
