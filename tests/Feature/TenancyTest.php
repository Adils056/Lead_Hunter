<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\OutreachSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** SaaS: every business sees only its own data, and the owner manages the businesses. */
class TenancyTest extends TestCase
{
    use RefreshDatabase;

    protected function as(int $tenantId, callable $fn): mixed
    {
        return app(TenantContext::class)->run($tenantId, $fn);
    }

    protected function user(string $email, int $tenantId, string $role = 'admin'): User
    {
        $user = new User(['name' => 'User ' . $email, 'email' => $email, 'password' => 'secret-pass-1', 'role' => $role, 'is_active' => true]);
        $user->tenant_id = $tenantId; // not mass-assignable
        $user->save();

        return $user;
    }

    protected function lead(string $name, int $tenantId): Lead
    {
        return $this->as($tenantId, function () use ($name) {
            $c = Company::create(['name' => $name, 'domain' => strtolower(str_replace(' ', '', $name)) . '.example', 'country' => 'Pakistan']);

            return Lead::create(['company_id' => $c->id, 'first_name' => 'Sam', 'full_name' => 'Sam ' . $name, 'email' => 'sam@' . $c->domain, 'contact_status' => 'identified']);
        });
    }

    public function test_each_business_sees_only_its_own_rows_and_new_rows_are_stamped(): void
    {
        $b = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter']);
        $mine = $this->lead('Eziline Prospect', 1);
        $theirs = $this->lead('Acme Prospect', $b->id);

        $this->assertSame(1, $mine->tenant_id);
        $this->assertSame($b->id, $theirs->tenant_id);
        $this->assertSame(['Eziline Prospect'], $this->as(1, fn () => Company::pluck('name')->all()));
        $this->assertSame(['Acme Prospect'], $this->as($b->id, fn () => Company::pluck('name')->all()));
        $this->assertNull($this->as($b->id, fn () => Lead::find($mine->id)), "another business's lead cannot be opened by id");
        $this->assertSame(2, Company::withoutGlobalScope('tenant')->count(), 'the owner screen can still see everything');
    }

    public function test_settings_and_per_business_unique_keys_are_separate(): void
    {
        $b = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter']);
        $this->as(1, fn () => OutreachSetting::current()->update(['max_daily_sends' => 40]));
        $theirs = $this->as($b->id, fn () => OutreachSetting::current());
        $this->assertNotSame(40, (int) $theirs->max_daily_sends, "a new business does not inherit Eziline's limit");
        $this->assertSame('dry_run', $theirs->mode, 'a new business starts in dry-run: nothing is e-mailed');
        $this->assertSame(2, OutreachSetting::withoutGlobalScope('tenant')->count());

        // the same provider can be set up by every business (it was unique across the whole database)
        foreach ([1, $b->id] as $id) {
            $this->as($id, fn () => Integration::create(['provider' => 'hunter', 'name' => 'Hunter', 'is_active' => true]));
        }
        $this->assertSame(2, Integration::withoutGlobalScope('tenant')->where('provider', 'hunter')->count());
    }

    public function test_users_of_every_business_can_log_in_and_see_only_their_own_data(): void
    {
        $b = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter']);
        $this->lead('Eziline Prospect', 1);
        $this->lead('Acme Prospect', $b->id);
        $this->user('boss@acme.test', $b->id);

        $this->post('/login', ['email' => 'boss@acme.test', 'password' => 'secret-pass-1'])->assertRedirect();
        $this->assertAuthenticated();
        $page = $this->get('/leads')->assertOk();
        $page->assertSee('Acme Prospect');
        $page->assertDontSee('Eziline Prospect');

        // and the other way round, so the page really lists leads (the check above is not an empty page)
        auth()->logout();
        $this->user('boss@eziline.test', 1);
        $this->post('/login', ['email' => 'boss@eziline.test', 'password' => 'secret-pass-1'])->assertRedirect();
        $this->get('/leads')->assertOk()->assertSee('Eziline Prospect')->assertDontSee('Acme Prospect');
    }

    public function test_a_suspended_business_is_logged_out(): void
    {
        $b = Tenant::create(['name' => 'Late Payer', 'slug' => 'late', 'status' => 'active', 'plan' => 'starter']);
        $user = $this->user('boss@late.test', $b->id);
        $this->actingAs($user)->get('/dashboard')->assertOk();

        $b->update(['status' => 'suspended']);
        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_only_the_owner_manages_businesses_and_a_new_business_starts_empty(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]); // an ordinary admin of Eziline
        $this->actingAs($admin)->get('/tenants')->assertForbidden();

        $owner = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $owner->forceFill(['is_super_admin' => true])->save();
        $this->lead('Eziline Prospect', 1);

        $this->actingAs($owner)->get('/tenants')->assertOk()->assertSee('Eziline');
        $this->actingAs($owner)->post('/tenants', ['name' => 'Acme Realty', 'plan' => 'trial', 'owner_name' => 'Ann Acme',
            'owner_email' => 'ann@acme.test', 'owner_password' => 'Welcome123'])->assertRedirect(route('tenants.index'));

        $acme = Tenant::where('slug', 'acme-realty')->firstOrFail();
        $this->assertSame('trial', $acme->status);
        $this->assertNotNull($acme->trial_ends_at);
        $this->assertSame('dry_run', $this->as($acme->id, fn () => OutreachSetting::current()->mode));

        // her admin logs in and finds an empty system, not Eziline's leads
        auth()->logout();
        $this->post('/login', ['email' => 'ann@acme.test', 'password' => 'Welcome123'])->assertRedirect();
        $this->get('/leads')->assertOk()->assertDontSee('Eziline Prospect');
        $this->get('/tenants')->assertForbidden();
    }

    public function test_the_first_business_cannot_be_suspended_and_plans_set_limits(): void
    {
        $owner = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $owner->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($owner)->put('/tenants/1', ['status' => 'suspended', 'plan' => 'internal'])->assertStatus(422);
        $this->assertSame('active', Tenant::find(1)->status);

        $b = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'trial']);
        $this->actingAs($owner)->put("/tenants/{$b->id}", ['status' => 'active', 'plan' => 'growth', 'paid_until' => '2027-01-31'])->assertRedirect();
        $this->assertSame(75, $b->fresh()->limits['emails_per_day']);
        $this->assertSame('2027-01-31', $b->fresh()->paid_until->format('Y-m-d'));
    }

    public function test_the_scheduler_helper_runs_a_command_once_for_every_active_tenant(): void
    {
        Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter']);
        Tenant::create(['name' => 'Late Payer', 'slug' => 'late', 'status' => 'suspended', 'plan' => 'starter']);
        $this->assertSame([1, 2], Tenant::scheduledIds(), 'a suspended business gets no automatic work');

        $this->artisan('leadpilot:each-tenant', ['run' => 'leadpilot:score-leads'])
            ->expectsOutputToContain('== tenant 1: leadpilot:score-leads')
            ->expectsOutputToContain('== tenant 2: leadpilot:score-leads')
            ->assertSuccessful();
    }

    public function test_a_queued_job_carries_the_business_that_dispatched_it(): void
    {
        config(['queue.default' => 'database']);
        $this->as(7, function () {
            $pending = dispatch(function () {
            });
            $pending = null; // a pending dispatch fires when it is destroyed: inside business 7, not after
        });
        $payload = json_decode(\Illuminate\Support\Facades\DB::table('jobs')->latest('id')->value('payload'), true);
        $this->assertSame(7, $payload['tenant_id']);

        app(TenantContext::class)->set(null);
        $this->assertSame(1, app(TenantContext::class)->id(), 'console and queue work with no business named belongs to the default business');
    }

    public function test_a_business_without_its_own_mailbox_can_send_nothing_and_cannot_read_the_installs_inbox(): void
    {
        config(['leadpilot.calendly.token' => 'tok', 'leadpilot.whatsapp.ezimk' => ['url' => 'https://x.test', 'appkey' => 'a', 'authkey' => 'b'],
            'leadpilot.imap.enabled' => true, 'leadpilot.imap.password' => 'pw']);
        $b = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter']);
        $this->as($b->id, fn () => OutreachSetting::current()->update(['mode' => 'live', 'emergency_stop' => false]));
        $this->as(1, fn () => OutreachSetting::current()->update(['mode' => 'live', 'emergency_stop' => false]));

        $reason = fn (int $t) => $this->as($t, fn () => \App\Services\Outreach\OutreachGuard::blockReason('outreach', null, 'x@y.test'));
        $this->assertStringContainsString('has not connected a tested mailbox', (string) $reason($b->id), 'even set to live, Acme cannot e-mail in Eziline\'s name');
        $this->assertStringNotContainsString('has not connected', (string) $reason(1));

        $this->assertFalse($this->as($b->id, fn () => app(\App\Services\Outreach\WhatsappGateway::class)->isConfigured()));
        $this->assertTrue($this->as(1, fn () => app(\App\Services\Outreach\WhatsappGateway::class)->isConfigured()));
        $this->assertFalse($this->as($b->id, fn () => app(\App\Services\Integrations\CalendlyClient::class)->isConfigured()));
        $this->assertStringContainsString('tested mailbox', (string) $this->as($b->id, fn () => app(\App\Services\Mail\ReplySyncService::class)->sync())['error']);
    }

    public function test_public_links_work_for_every_business(): void
    {
        $b = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter']);
        $lead = $this->lead('Acme Prospect', $b->id);
        $report = $this->as($b->id, fn () => \App\Models\WebsiteReport::create(['company_id' => $lead->company_id, 'share_token' => str_repeat('a', 40), 'benchmark' => []]));

        // a visitor is not logged in: the report finds its own business (not the first one) and counts the view there
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120'])->post('/r/' . $report->share_token . '/seen')->assertNoContent();
        $this->assertSame(1, (int) $this->as($b->id, fn () => \App\Models\WebsiteReport::first()->view_count));

        // an unsubscribe link built for Acme names Acme; the first business's links stay as they were
        $acme = $this->as($b->id, fn () => \App\Services\Outreach\OutreachMailer::unsubscribeUrl($lead->email));
        $first = $this->as(1, fn () => \App\Services\Outreach\OutreachMailer::unsubscribeUrl($lead->email));
        $this->assertStringContainsString('t=' . $b->id, $acme);
        $this->assertStringNotContainsString('t=', $first);
        $this->get($acme)->assertOk();
        $this->assertTrue($this->as($b->id, fn () => \App\Models\Suppression::where('email', $lead->email)->exists()));
        $this->assertFalse($this->as(1, fn () => \App\Models\Suppression::where('email', $lead->email)->exists()), "Acme's unsubscribe does not suppress the address for Eziline");
    }
}
