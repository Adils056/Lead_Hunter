<?php

namespace Tests\Feature;

use App\Models\EmailTemplate;
use App\Models\IcpProfile;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Company;
use App\Models\OutreachSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenancy\Onboarding;
use App\Services\Tenancy\StarterKit;
use App\Support\Agency;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 3-A: a new business has its own identity and does not start with an empty system. */
class NewBusinessStartTest extends TestCase
{
    use RefreshDatabase;

    protected function as(int $tenantId, callable $fn): mixed
    {
        return app(TenantContext::class)->run($tenantId, $fn);
    }

    protected function owner(): User
    {
        $u = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $u->forceFill(['is_super_admin' => true])->save();

        return $u;
    }

    protected function createBusiness(): Tenant
    {
        $this->actingAs($this->owner())->post('/tenants', ['name' => 'Acme Realty', 'plan' => 'trial', 'owner_name' => 'Ann Acme',
            'owner_email' => 'ann@acme.test', 'owner_password' => 'Welcome123'])->assertRedirect(route('tenants.index'));

        return Tenant::where('slug', 'acme-realty')->firstOrFail();
    }

    public function test_the_first_business_keeps_the_installs_identity_and_a_business_never_borrows_it(): void
    {
        config(['leadpilot.agency' => ['name' => 'Eziline Software House', 'sender_name' => 'Ismail', 'website' => 'https://eziline.com', 'booking_url' => 'https://cal.test/ez']]);
        $this->assertSame(['Eziline Software House', 'Ismail', 'https://eziline.com', 'https://cal.test/ez'], array_values($this->as(1, fn () => Agency::all())));

        $acme = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter']);
        $all = $this->as($acme->id, fn () => Agency::all());
        $this->assertSame('Acme Realty', $all['name'], 'the name falls back to the business name, never to Eziline');
        $this->assertSame('', $all['sender_name']);
        $this->assertSame('', $all['website']);
        $this->assertNull($all['booking_url']);
        $this->assertSame(['sender name', 'website'], $this->as($acme->id, fn () => Agency::missing()));
        $this->assertSame([], $this->as(1, fn () => Agency::missing()));

        $acme->update(['profile' => ['sender_name' => 'Ann', 'website' => 'https://acme.test']]);
        $this->assertSame([], $this->as($acme->id, fn () => Agency::missing()));
        $this->assertSame('Ann', $this->as($acme->id, fn () => Agency::get('sender_name')));
        $this->assertSame('Ismail', $this->as(1, fn () => Agency::get('sender_name')), 'Eziline is unchanged');
    }

    public function test_the_signature_and_the_report_use_the_businesss_own_name(): void
    {
        config(['leadpilot.agency' => ['name' => 'Eziline Software House', 'sender_name' => 'Ismail', 'website' => 'https://eziline.com', 'booking_url' => null]]);
        $acme = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter', 'profile' => ['name' => 'Acme Realty', 'sender_name' => 'Ann', 'website' => 'https://acme.test']]);
        $sig = $this->as($acme->id, fn () => OutreachSetting::current()->signature());
        $this->assertStringContainsString('Ann', $sig);
        $this->assertStringContainsString('Acme Realty', $sig);
        $this->assertStringNotContainsString('Eziline', $sig);
        $this->assertStringContainsString('Ismail', $this->as(1, fn () => OutreachSetting::current()->signature()));
    }

    public function test_an_admin_saves_the_business_profile_and_a_user_cannot(): void
    {
        $acme = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter']);
        $admin = new User(['name' => 'Ann', 'email' => 'ann@acme.test', 'password' => 'secret-pass-1', 'role' => 'admin', 'is_active' => true]);
        $admin->tenant_id = $acme->id;
        $admin->save();
        $user = new User(['name' => 'Sara', 'email' => 'sara@acme.test', 'password' => 'secret-pass-1', 'role' => 'sales', 'is_active' => true]);
        $user->tenant_id = $acme->id;
        $user->save();

        $this->actingAs($user)->get('/settings/business')->assertForbidden();
        $this->actingAs($admin)->get('/settings/business')->assertOk()->assertSee('Still missing');
        $this->actingAs($admin)->post('/settings/business', ['name' => 'Acme Realty', 'sender_name' => 'Ann', 'website' => 'javascript:alert(1)'])->assertSessionHasErrors('website');
        $this->actingAs($admin)->post('/settings/business', ['name' => 'Acme Realty', 'sender_name' => 'Ann Lee', 'website' => 'https://acme.test'])->assertRedirect();
        $this->assertSame('Ann Lee', $acme->fresh()->profile['sender_name']);
        $this->actingAs($admin)->get('/settings/business')->assertOk()->assertDontSee('Still missing');
        $this->assertNull(Tenant::find(1)->profile, "the first business's profile is untouched");
    }

    public function test_a_new_business_gets_templates_and_switched_off_target_profiles_and_the_first_business_is_not_touched(): void
    {
        $acme = $this->createBusiness();

        $this->assertGreaterThan(0, $this->as($acme->id, fn () => EmailTemplate::count()));
        $profiles = $this->as($acme->id, fn () => IcpProfile::orderBy('name')->get());
        $this->assertCount(3, $profiles);
        $this->assertSame([false, false, false], $profiles->map->is_active->all(), 'nothing is hunted until the admin chooses');
        $this->assertSame([], $profiles->firstWhere('name', 'Local businesses with weak or no websites')->cities ?? [], 'no city: the admin sets it');
        $this->assertSame('Acme Realty', $acme->profile['name'], 'the business name is already filled in');
        $this->assertSame(0, $this->as(1, fn () => IcpProfile::where('name', 'Companies hiring developers')->count()), 'Eziline got none of them');

        // running it again changes and duplicates nothing
        $again = app(StarterKit::class)->apply($acme->id);
        $this->assertSame(['templates' => 0, 'profiles' => 0], $again);
        $this->assertCount(3, $this->as($acme->id, fn () => IcpProfile::all()));

        // the same through the command, for a business created before this existed
        $old = Tenant::create(['name' => 'Old Co', 'slug' => 'old', 'status' => 'active', 'plan' => 'starter']);
        $this->artisan('leadpilot:starter-kit', ['tenant' => $old->id])->expectsOutputToContain('3 target profile(s) added')->assertSuccessful();
        $this->artisan('leadpilot:starter-kit', ['tenant' => 999])->assertFailed();
    }

    public function test_the_dashboard_checklist_follows_the_four_steps_for_a_new_business_only(): void
    {
        $acme = $this->createBusiness();
        $admin = User::withoutGlobalScope('tenant')->where('email', 'ann@acme.test')->firstOrFail();

        $steps = $this->as($acme->id, fn () => Onboarding::steps());
        $this->assertSame([false, false, false, false, false], array_column($steps, 'done'));
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertSee('Get started')->assertSee('Connect your mailbox')->assertSee('0 of 5 done');

        // fill in the profile, switch a profile on, go live: those steps tick; the mailbox is still open
        $this->actingAs($admin)->post('/settings/business', ['name' => 'Acme Realty', 'sender_name' => 'Ann', 'website' => 'https://acme.test']);
        $this->as($acme->id, function () {
            IcpProfile::first()->update(['is_active' => true]);
            OutreachSetting::current()->update(['mode' => 'live']);
        });
        $this->assertSame([true, false, false, true, true], array_column($this->as($acme->id, fn () => Onboarding::steps()), 'done'));
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertSee('3 of 5 done');

        $this->actingAs($admin)->post('/settings/offers/mode', ['mode' => 'web'])->assertRedirect(); // chose the built-in offers
        $i = new Integration(['provider' => 'mailbox', 'name' => 'Mailbox']);
        $this->as($acme->id, function () use ($i) {
            $i->status = 'verified';
            $i->is_active = true;
            $i->settings = ['from_email' => 'ann@acme.test'];
            $i->save();
        });
        $this->assertTrue($this->as($acme->id, fn () => Onboarding::complete()));
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertDontSee('Get started');

        // the first business never sees it
        $this->assertSame([], $this->as(1, fn () => Onboarding::steps()));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]))->get('/dashboard')->assertOk()->assertDontSee('Get started');
    }
}
