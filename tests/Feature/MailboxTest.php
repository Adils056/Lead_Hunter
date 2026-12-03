<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\OutreachSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Mail\ReplySyncService;
use App\Services\Mail\TenantMailbox;
use App\Services\Outreach\OutreachGuard;
use App\Services\Outreach\OutreachMailer;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Phase 2: every business sends from, and reads replies in, its own mailbox. */
class MailboxTest extends TestCase
{
    use RefreshDatabase;

    protected array $form = ['from_name' => 'Ann at Acme', 'from_email' => 'ann@acme.test', 'smtp_host' => '8.8.8.8', 'smtp_port' => 587,
        'smtp_username' => 'ann@acme.test', 'smtp_password' => 'App-Pass-123', 'imap_host' => '8.8.4.4', 'imap_port' => 993];

    protected function as(int $tenantId, callable $fn): mixed
    {
        return app(TenantContext::class)->run($tenantId, $fn);
    }

    protected function business(array $limits = []): array
    {
        $t = Tenant::create(['name' => 'Acme Realty', 'slug' => 'acme', 'status' => 'active', 'plan' => 'starter', 'limits' => $limits ?: null]);
        $admin = new User(['name' => 'Ann', 'email' => 'ann@acme.test', 'password' => 'secret-pass-1', 'role' => 'admin', 'is_active' => true]);
        $admin->tenant_id = $t->id;
        $admin->save();

        return [$t, $admin];
    }

    /** Makes the connection test succeed or fail without any network. */
    protected function fakeTest(array &$result): void
    {
        $this->app->bind(TenantMailbox::class, function ($app) use (&$result) {
            return new class($app->make(TenantContext::class), $result) extends TenantMailbox {
                public function __construct(TenantContext $t, protected array &$result)
                {
                    parent::__construct($t);
                }

                public function test(array $s, ?\App\Services\Mail\ImapTransport $t = null): array
                {
                    return $this->result;
                }
            };
        });
    }

    public function test_the_first_business_sees_the_installs_mailbox_and_cannot_change_it_here(): void
    {
        config(['mail.from.address' => 'leads@install.test']);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin)->get('/settings/mailbox')->assertOk()->assertSee("install's own mailbox", false)->assertSee('leads@install.test');
        $this->actingAs($admin)->post('/settings/mailbox', $this->form)->assertStatus(422);
        $this->assertTrue($this->as(1, fn () => app(TenantMailbox::class)->isReady()));
    }

    public function test_only_an_admin_can_open_the_mailbox_screen(): void
    {
        [$t] = $this->business();
        $user = new User(['name' => 'Sara', 'email' => 'sara@acme.test', 'password' => 'secret-pass-1', 'role' => 'sales', 'is_active' => true]);
        $user->tenant_id = $t->id;
        $user->save();
        $this->actingAs($user)->get('/settings/mailbox')->assertForbidden();
        $this->actingAs($user)->post('/settings/mailbox', $this->form)->assertForbidden();
        $this->actingAs($user)->post('/settings/mailbox/test')->assertForbidden();
    }

    public function test_a_business_saves_its_mailbox_encrypted_and_must_test_it_before_anything_is_sent(): void
    {
        [$t, $admin] = $this->business();
        $this->actingAs($admin)->post('/settings/mailbox', $this->form)->assertRedirect(route('settings.mailbox'));

        $i = Integration::withoutGlobalScope('tenant')->where('provider', 'mailbox')->firstOrFail();
        $this->assertSame($t->id, $i->tenant_id);
        $this->assertSame('untested', $i->status);
        $this->assertStringNotContainsString('App-Pass-123', (string) $i->getRawOriginal('credentials'), 'the password is stored encrypted');
        $this->assertSame('App-Pass-123', $i->getDecryptedCredentials()['smtp_password']);
        $this->assertSame('ann@acme.test', $i->settings['from_email']);

        // the page never shows the password again
        $this->actingAs($admin)->get('/settings/mailbox')->assertOk()->assertDontSee('App-Pass-123')->assertSee('Saved, not tested yet');
        // and the Integrations screen does not list it
        $this->actingAs($admin)->get('/settings/integrations')->assertOk()->assertDontSee('ann@acme.test');

        // saved but untested: nothing is sent, replies are not read
        $this->assertStringContainsString('has not connected a tested mailbox', (string) $this->as($t->id, fn () => OutreachGuard::blockReason('outreach', null, 'x@y.test')));
        $this->assertFalse($this->as($t->id, fn () => app(ReplySyncService::class)->isConfigured()));
    }

    public function test_a_passing_test_opens_sending_and_reply_reading_and_a_failing_one_does_not(): void
    {
        config(['app.url' => 'https://hunter.example.com']);
        [$t, $admin] = $this->business();
        $result = ['smtp' => null, 'imap' => null];
        $this->fakeTest($result);
        $this->actingAs($admin)->post('/settings/mailbox', $this->form);

        $result = ['smtp' => 'The server refused the username or password.', 'imap' => null];
        $this->actingAs($admin)->post('/settings/mailbox/test')->assertSessionHasErrors('test');
        $i = Integration::withoutGlobalScope('tenant')->where('provider', 'mailbox')->first();
        $this->assertSame('failed', $i->status);
        $this->assertStringContainsString('Sending: The server refused', $i->last_error);
        $this->assertFalse($this->as($t->id, fn () => app(TenantMailbox::class)->isReady()));

        $result = ['smtp' => null, 'imap' => null];
        $this->actingAs($admin)->post('/settings/mailbox/test')->assertRedirect()->assertSessionHas('success');
        $this->assertSame('verified', $i->fresh()->status);
        $this->assertTrue($this->as($t->id, fn () => app(TenantMailbox::class)->isReady()));
        $this->assertTrue($this->as($t->id, fn () => app(ReplySyncService::class)->isConfigured()));
        $imap = $this->as($t->id, fn () => app(TenantMailbox::class)->imap());
        $this->assertSame(['8.8.4.4', 993, 'ann@acme.test', 'App-Pass-123'], [$imap['host'], $imap['port'], $imap['username'], $imap['password']], 'blank IMAP login = the SMTP one');

        // it must also say who it is (Settings → Business profile) before anything is sent in its name
        $this->as($t->id, fn () => OutreachSetting::current()->update(['mode' => 'live', 'emergency_stop' => false]));
        $this->assertStringContainsString('Business profile', (string) $this->as($t->id, fn () => OutreachGuard::blockReason('outreach', null, 'x@y.test')));
        $this->actingAs($admin)->post('/settings/business', ['name' => 'Acme Realty', 'sender_name' => 'Ann', 'website' => 'https://acme.test'])->assertRedirect();

        $this->assertNull($this->as($t->id, fn () => OutreachGuard::blockReason('outreach', null, 'x@y.test')));
        $this->as($t->id, fn () => OutreachSetting::current()->update(['mode' => 'dry_run']));
        $this->assertStringContainsString('DRY-RUN', (string) $this->as($t->id, fn () => OutreachGuard::blockReason('outreach', null, 'x@y.test')), 'a new business is in dry-run until it switches sending on');
        $this->as($t->id, fn () => OutreachSetting::current()->update(['mode' => 'live']));
        $this->assertNull($this->as($t->id, fn () => OutreachGuard::blockReason('outreach', null, 'x@y.test')));

        // changing any setting makes the test necessary again
        $this->actingAs($admin)->post('/settings/mailbox', ['smtp_port' => 465] + $this->form);
        $this->assertSame('untested', $i->fresh()->status);
        $this->assertNotNull($this->as($t->id, fn () => OutreachGuard::blockReason('outreach', null, 'x@y.test')));
    }

    public function test_mail_goes_out_through_the_businesss_own_mailbox_not_the_installs(): void
    {
        config(['mail.from.address' => 'leads@install.test', 'mail.default' => 'array']);
        [$t] = $this->business();
        $this->app->bind(TenantMailbox::class, fn ($app) => new class($app->make(TenantContext::class)) extends TenantMailbox {
            public function isReady(): bool
            {
                return true;
            }

            public function fromAddress(): string
            {
                return $this->usesInstallMailbox() ? parent::fromAddress() : 'ann@acme.test';
            }

            public function fromName(): string
            {
                return $this->usesInstallMailbox() ? parent::fromName() : 'Ann at Acme';
            }

            public function mailer(): string
            {
                return 'array';
            }
        });

        $from = function (int $tenant) {
            $this->as($tenant, fn () => app(OutreachMailer::class)->send('lead@x.test', 'Lee', 'Hello', 'Hi there'));
            $msgs = Mail::mailer('array')->getSymfonyTransport()->messages();

            return $msgs[count($msgs) - 1]->getOriginalMessage()->getFrom()[0]->getAddress();
        };
        $this->assertSame('ann@acme.test', $from($t->id));
        $this->assertSame('leads@install.test', $from(1));
    }

    public function test_the_smtp_settings_become_a_mailer_of_their_own(): void
    {
        [$t] = $this->business();
        $this->as($t->id, function () {
            $i = new Integration(['provider' => 'mailbox', 'name' => 'Mailbox']);
            $i->settings = ['from_email' => 'ann@acme.test', 'from_name' => 'Ann', 'smtp_host' => 'smtp.acme.test', 'smtp_port' => 465, 'imap_host' => 'imap.acme.test', 'imap_port' => 993];
            $i->encrypted_credentials = ['smtp_username' => 'ann', 'smtp_password' => 'pw'];
            $i->status = 'verified';
            $i->is_active = true;
            $i->save();
        });
        $name = $this->as($t->id, fn () => app(TenantMailbox::class)->mailer());
        $this->assertSame('tenant_' . $t->id, $name);
        $c = config("mail.mailers.{$name}");
        $this->assertSame(['smtp', 'smtps', 'smtp.acme.test', 465, 'ann', 'pw'], [$c['transport'], $c['scheme'], $c['host'], $c['port'], $c['username'], $c['password']]);
    }

    public function test_a_business_cannot_point_the_server_at_private_addresses_or_odd_ports(): void
    {
        [, $admin] = $this->business();
        foreach ([['smtp_host' => '127.0.0.1'], ['smtp_host' => '10.0.0.5'], ['smtp_host' => '169.254.169.254'], ['smtp_host' => 'localhost'], ['smtp_host' => '192.168.1.10']] as $bad) {
            $this->actingAs($admin)->post('/settings/mailbox', $bad + $this->form)->assertSessionHasErrors('smtp_host');
        }
        $this->actingAs($admin)->post('/settings/mailbox', ['smtp_port' => 3306] + $this->form)->assertSessionHasErrors('smtp_host');
        $this->actingAs($admin)->post('/settings/mailbox', ['imap_port' => 143] + $this->form)->assertSessionHasErrors('imap_host');
        $this->actingAs($admin)->post('/settings/mailbox', ['imap_host' => '10.1.1.1'] + $this->form)->assertSessionHasErrors('imap_host');
        $this->assertSame(0, Integration::withoutGlobalScope('tenant')->where('provider', 'mailbox')->count(), 'nothing was saved');
        $this->assertNull(TenantMailbox::hostProblem('8.8.8.8', 587, TenantMailbox::SMTP_PORTS));
    }

    public function test_the_plan_caps_the_daily_send_limit_but_not_the_first_business(): void
    {
        [$t] = $this->business(['emails_per_day' => 10]);
        $s = $this->as($t->id, fn () => OutreachSetting::current());
        $s->update(['max_daily_sends' => 400]);
        $this->assertSame(10, $s->fresh()->max_daily_sends, 'an admin cannot raise it past the plan');

        $first = $this->as(1, fn () => OutreachSetting::current());
        $first->update(['max_daily_sends' => 300]);
        $this->assertSame(300, $first->fresh()->max_daily_sends);

        $t->update(['limits' => ['emails_per_day' => 75]]); // an upgrade is felt at once
        $this->assertSame(75, $s->fresh()->max_daily_sends);
    }

    public function test_one_business_wrong_imap_password_does_not_switch_off_reply_reading_for_the_others(): void
    {
        [$t] = $this->business();
        $svc = app(\App\Services\Integrations\ProviderHealthService::class);
        foreach (range(1, 6) as $i) {
            $svc->failure('imap:' . $t->id, 'AUTHENTICATIONFAILED');
        }
        $this->assertFalse($svc->isAvailable('imap:' . $t->id));
        $this->assertTrue($svc->isAvailable('imap'), "Eziline's reply reading is untouched");
    }
}
