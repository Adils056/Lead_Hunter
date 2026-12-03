<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Integrations\CalendlyClient;
use App\Services\Integrations\TenantConnections;
use App\Services\Outreach\WhatsappGateway;
use App\Services\Outreach\WhatsappInbox;
use App\Services\Outreach\WhatsappOutreach;
use App\Support\Tenancy\TenantContext;
use App\Support\WhatsappChatLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Each business connects its own Calendly and WhatsApp number; nobody borrows the install's. */
class ConnectionsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $acme;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leadpilot.calendly.token' => 'INSTALL-CALENDLY-TOKEN-0000', 'leadpilot.calendly.api' => 'https://api.calendly.com',
            'leadpilot.whatsapp.ezimk' => ['url' => 'https://ezimk.test/api/create-message', 'appkey' => 'INSTALL-APPKEY', 'authkey' => 'INSTALL-AUTHKEY'],
            'leadpilot.whatsapp.chat_number' => '923001111111', 'leadpilot.whatsapp.webhook_token' => 'install-webhook-token']);
        $this->acme = Tenant::create(['name' => 'Acme Books', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter']);
        $this->admin = $this->person('ann@acme.test', $this->acme->id);
    }

    protected function person(string $email, int $tenantId, string $role = 'admin'): User
    {
        $u = new User(['name' => 'Ann', 'email' => $email, 'password' => 'secret-pass-1', 'role' => $role, 'is_active' => true]);
        $u->tenant_id = $tenantId;
        $u->save();

        return $u;
    }

    protected function as(int $tenantId, callable $fn): mixed
    {
        return app(TenantContext::class)->run($tenantId, $fn);
    }

    public function test_the_first_business_keeps_the_installs_accounts_and_cannot_use_the_screen(): void
    {
        $this->assertSame('INSTALL-CALENDLY-TOKEN-0000', $this->as(1, fn () => app(TenantConnections::class)->calendlyToken()));
        $this->assertTrue($this->as(1, fn () => app(CalendlyClient::class)->isConfigured()));
        $this->assertTrue($this->as(1, fn () => app(WhatsappGateway::class)->isConfigured()));
        $this->assertSame('923001111111', $this->as(1, fn () => WhatsappChatLink::number()));
        $first = $this->as(1, fn () => User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->actingAs($first)->get('/settings/connections')->assertNotFound();
    }

    public function test_another_business_has_nothing_until_it_connects_its_own(): void
    {
        $this->assertFalse($this->as($this->acme->id, fn () => app(CalendlyClient::class)->isConfigured()));
        $this->assertFalse($this->as($this->acme->id, fn () => app(WhatsappGateway::class)->isConfigured()));
        $this->assertNull($this->as($this->acme->id, fn () => WhatsappChatLink::number()), "it is never given Eziline's number");
        $send = $this->as($this->acme->id, fn () => app(WhatsappGateway::class)->send('923009999999', 'hi'));
        $this->assertFalse($send['ok']);
        $this->actingAs($this->admin)->get('/settings/connections')->assertOk()->assertSee('Not connected');
    }

    public function test_a_calendly_token_is_tested_before_it_is_saved_and_stored_encrypted(): void
    {
        // Calendly accepts only the business's real token (the client retries a refusal, so answer by token, not by order)
        Http::fake(fn ($request) => str_contains((string) $request->header('Authorization')[0], 'ACME-CALENDLY-TOKEN')
            ? Http::response(['resource' => ['uri' => 'https://api.calendly.com/users/ABC', 'name' => 'Ann Acme', 'email' => 'ann@acme.test']], 200)
            : Http::response(['title' => 'Unauthenticated'], 401));

        $this->actingAs($this->admin)->post('/settings/connections/calendly', ['token' => 'ACME-CALENDLY-TOKEN-1234567890'])->assertRedirect()->assertSessionHas('success');
        $i = Integration::withoutGlobalScope('tenant')->where('provider', 'calendly')->firstOrFail();
        $this->assertSame([$this->acme->id, 'verified'], [$i->tenant_id, $i->status]);
        $this->assertStringNotContainsString('ACME-CALENDLY-TOKEN', (string) $i->getRawOriginal('credentials'));
        $this->assertSame('ACME-CALENDLY-TOKEN-1234567890', $this->as($this->acme->id, fn () => app(TenantConnections::class)->calendlyToken()));
        $this->assertSame('INSTALL-CALENDLY-TOKEN-0000', $this->as(1, fn () => app(TenantConnections::class)->calendlyToken()), "Eziline's token is untouched");
        $this->actingAs($this->admin)->get('/settings/connections')->assertOk()->assertSee('Ann Acme')->assertDontSee('ACME-CALENDLY-TOKEN');

        // a token Calendly refuses is not saved, and does not replace the good one
        $this->actingAs($this->admin)->post('/settings/connections/calendly', ['token' => 'WRONG-TOKEN-WRONG-TOKEN-0000'])->assertSessionHasErrors('calendly');
        $this->assertSame('ACME-CALENDLY-TOKEN-1234567890', $this->as($this->acme->id, fn () => app(TenantConnections::class)->calendlyToken()));

        // it is the business's token that goes to Calendly
        $this->as($this->acme->id, fn () => app(CalendlyClient::class)->me());
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer ACME-CALENDLY-TOKEN-1234567890'));

        $this->actingAs($this->admin)->delete('/settings/connections/calendly')->assertRedirect();
        $this->assertFalse($this->as($this->acme->id, fn () => app(CalendlyClient::class)->isConfigured()));
    }

    public function test_a_business_connects_its_own_whatsapp_and_cannot_use_the_installs_or_another_businesss_key(): void
    {
        $this->actingAs($this->admin)->post('/settings/connections/whatsapp', ['appkey' => 'INSTALL-APPKEY', 'authkey' => 'x', 'chat_number' => '923002222222'])->assertSessionHasErrors('appkey');
        $this->actingAs($this->admin)->post('/settings/connections/whatsapp', ['appkey' => 'ACME-APPKEY', 'authkey' => 'ACME-AUTHKEY', 'chat_number' => 'abc'])->assertSessionHasErrors('chat_number');
        $this->actingAs($this->admin)->post('/settings/connections/whatsapp', ['appkey' => 'ACME-APPKEY', 'authkey' => 'ACME-AUTHKEY', 'chat_number' => '+92 300 2222222'])->assertRedirect()->assertSessionHas('success');

        $i = Integration::withoutGlobalScope('tenant')->where('provider', 'whatsapp')->firstOrFail();
        $this->assertStringNotContainsString('ACME-APPKEY', (string) $i->getRawOriginal('credentials'));
        $this->assertSame('923002222222', $this->as($this->acme->id, fn () => WhatsappChatLink::number()));
        $this->assertTrue($this->as($this->acme->id, fn () => app(WhatsappGateway::class)->isConfigured()));
        $this->assertSame('923001111111', $this->as(1, fn () => WhatsappChatLink::number()), 'Eziline keeps its own number');

        // it is this business's keys that go to the gateway
        Http::fake(['ezimk.test/*' => Http::response(['message_status' => 'Success'], 200)]);
        $this->assertTrue($this->as($this->acme->id, fn () => app(WhatsappGateway::class)->send('923009999999', 'Thanks for writing'))['ok']);
        Http::assertSent(fn ($r) => str_contains((string) $r->body(), 'ACME-APPKEY') && !str_contains((string) $r->body(), 'INSTALL-APPKEY'));

        // a second business cannot take the same key (one number, one business)
        $other = Tenant::create(['name' => 'Other Co', 'slug' => 'other', 'status' => 'active', 'plan' => 'starter']);
        $otherAdmin = $this->person('bob@other.test', $other->id);
        $this->actingAs($otherAdmin)->post('/settings/connections/whatsapp', ['appkey' => 'ACME-APPKEY', 'authkey' => 'z', 'chat_number' => '923003333333'])->assertSessionHasErrors('appkey');
        $this->assertNull($this->as($other->id, fn () => WhatsappChatLink::number()));

        // the page shows a private webhook address once, never the keys
        $page = $this->actingAs($this->admin)->get('/settings/connections')->assertOk();
        $page->assertSee('/webhooks/whatsapp/')->assertDontSee('ACME-APPKEY')->assertDontSee('ACME-AUTHKEY');
    }

    public function test_a_whatsapp_message_is_read_for_the_business_whose_webhook_it_came_to(): void
    {
        $this->actingAs($this->admin)->post('/settings/connections/whatsapp', ['appkey' => 'ACME-APPKEY', 'authkey' => 'ACME-AUTHKEY', 'chat_number' => '923002222222']);
        $token = $this->as($this->acme->id, fn () => app(TenantConnections::class)->webhookToken());
        $this->assertSame(40, strlen($token));
        $this->assertSame($this->acme->id, TenantConnections::tenantForWebhook($token));
        $this->assertSame(1, TenantConnections::tenantForWebhook('install-webhook-token'));
        $this->assertNull(TenantConnections::tenantForWebhook('wrong'));

        $this->get('/webhooks/whatsapp/' . $token)->assertOk()->assertJson(['ok' => true]);
        $this->get('/webhooks/whatsapp/wrong')->assertNotFound();

        // a business's chat link carries its own number and its own name
        $lead = $this->as($this->acme->id, function () {
            $c = Company::create(['name' => 'Karim Kitchen', 'domain' => 'karim.example', 'country' => 'Pakistan']);

            return Lead::create(['company_id' => $c->id, 'first_name' => 'Karim', 'full_name' => 'Karim Shah', 'email' => 'k@karim.example', 'contact_status' => 'identified']);
        });
        $link = $this->as($this->acme->id, fn () => WhatsappChatLink::forLead($lead));
        $this->assertStringContainsString('wa.me/923002222222', $link);
        $this->assertStringNotContainsString('923001111111', $link);

        // disconnecting deletes the keys and the webhook stops working
        $this->actingAs($this->admin)->delete('/settings/connections/whatsapp')->assertRedirect();
        $this->assertNull(TenantConnections::tenantForWebhook($token));
        $this->get('/webhooks/whatsapp/' . $token)->assertNotFound();
        $this->assertFalse($this->as($this->acme->id, fn () => app(WhatsappGateway::class)->isConfigured()));
    }

    public function test_first_whatsapp_messages_to_strangers_stay_the_installs_own(): void
    {
        config(['leadpilot.whatsapp.outreach' => ['enabled' => true, 'daily_cap' => 10, 'per_run' => 3]]);
        $this->actingAs($this->admin)->post('/settings/connections/whatsapp', ['appkey' => 'ACME-APPKEY', 'authkey' => 'ACME-AUTHKEY', 'chat_number' => '923002222222']);
        $why = $this->as($this->acme->id, fn () => app(WhatsappOutreach::class)->blockReason());
        $this->assertStringContainsString('answering people who write first', (string) $why);
    }

    public function test_only_an_admin_opens_connections_and_other_businesses_cannot_see_the_rows(): void
    {
        $user = $this->person('sara@acme.test', $this->acme->id, 'sales');
        $this->actingAs($user)->get('/settings/connections')->assertForbidden();
        $this->actingAs($user)->post('/settings/connections/whatsapp', ['appkey' => 'a', 'authkey' => 'b', 'chat_number' => '923002222222'])->assertForbidden();

        $this->actingAs($this->admin)->post('/settings/connections/whatsapp', ['appkey' => 'ACME-APPKEY', 'authkey' => 'ACME-AUTHKEY', 'chat_number' => '923002222222']);
        $this->assertSame(0, $this->as(1, fn () => Integration::where('provider', 'whatsapp')->count()));
        $this->actingAs($this->admin)->get('/settings/integrations')->assertOk()->assertDontSee('ACME-APPKEY');
    }
}
