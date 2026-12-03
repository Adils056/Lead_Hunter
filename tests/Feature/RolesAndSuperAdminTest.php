<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Lead;
use App\Models\OutreachSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Super admin (owner) > Admin (one business) > User (added by an admin). */
class RolesAndSuperAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function as(int $tenantId, callable $fn): mixed
    {
        return app(TenantContext::class)->run($tenantId, $fn);
    }

    protected function person(string $email, int $tenantId, string $role = 'admin', bool $super = false): User
    {
        $u = new User(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'secret-pass-1', 'role' => $role, 'is_active' => true]);
        $u->tenant_id = $tenantId;
        $u->is_super_admin = $super;
        $u->save();

        return $u;
    }

    protected function business(string $name = 'Acme Realty', array $limits = []): Tenant
    {
        return Tenant::create(['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'status' => 'active', 'plan' => 'starter', 'limits' => $limits ?: null]);
    }

    protected function lead(string $name, int $tenantId): Lead
    {
        return $this->as($tenantId, function () use ($name) {
            $c = Company::create(['name' => $name, 'domain' => strtolower(str_replace(' ', '', $name)) . '.example', 'country' => 'Pakistan']);

            return Lead::create(['company_id' => $c->id, 'first_name' => 'Sam', 'full_name' => 'Sam ' . $name, 'email' => 'sam@' . $c->domain, 'contact_status' => 'identified']);
        });
    }

    public function test_an_admin_adds_a_user_and_the_new_person_is_always_a_plain_user(): void
    {
        $acme = $this->business();
        $admin = $this->person('boss@acme.test', $acme->id);

        $this->actingAs($admin)->post('/team', ['name' => 'Sara Sales', 'email' => 'sara@acme.test', 'password' => 'Welcome123', 'role' => 'admin'])
            ->assertRedirect(route('team.index'));

        $sara = User::withoutGlobalScope('tenant')->where('email', 'sara@acme.test')->firstOrFail();
        $this->assertSame('sales', $sara->role, 'even when an admin tries to add an admin');
        $this->assertSame($acme->id, $sara->tenant_id, "she joins the admin's own business");
        $this->assertSame('User', $sara->roleLabel());
        $this->assertTrue(Hash::check('Welcome123', $sara->password));
    }

    public function test_users_cannot_open_team_or_businesses_and_admins_cannot_open_businesses(): void
    {
        $acme = $this->business();
        $admin = $this->person('boss@acme.test', $acme->id);
        $user = $this->person('sara@acme.test', $acme->id, 'sales');

        $this->actingAs($user)->get('/team')->assertForbidden();
        $this->actingAs($user)->post('/team', ['name' => 'X', 'email' => 'x@acme.test', 'password' => 'Welcome123'])->assertForbidden();
        $this->actingAs($user)->get('/tenants')->assertForbidden();
        $this->actingAs($admin)->get('/team')->assertOk()->assertSee('Sara');
        $this->actingAs($admin)->get('/tenants')->assertForbidden();
        $this->actingAs($admin)->post('/tenants/' . $acme->id . '/enter')->assertForbidden();
        $this->actingAs($admin)->delete('/tenants/' . $acme->id)->assertForbidden();
    }

    public function test_the_plan_limits_how_many_people_an_admin_can_add_but_not_the_super_admin(): void
    {
        $acme = $this->business('Acme Realty', ['users' => 2]);
        $admin = $this->person('boss@acme.test', $acme->id);
        $this->actingAs($admin)->post('/team', ['name' => 'One', 'email' => 'one@acme.test', 'password' => 'Welcome123'])->assertRedirect(route('team.index'));
        $this->actingAs($admin)->post('/team', ['name' => 'Two', 'email' => 'two@acme.test', 'password' => 'Welcome123'])->assertSessionHasErrors('email');
        $this->assertSame(2, User::withoutGlobalScope('tenant')->where('tenant_id', $acme->id)->count());

        $owner = $this->person('owner@eziline.test', 1, 'admin', true);
        $this->actingAs($owner)->withSession(['acting_tenant_id' => $acme->id])
            ->post('/team', ['name' => 'Two', 'email' => 'two@acme.test', 'password' => 'Welcome123'])->assertRedirect(route('team.index'));
        $this->assertSame(3, User::withoutGlobalScope('tenant')->where('tenant_id', $acme->id)->count());
    }

    public function test_an_admin_manages_users_but_not_admins_or_himself_or_another_business(): void
    {
        $acme = $this->business();
        $other = $this->business('Other Co');
        $boss = $this->person('boss@acme.test', $acme->id);
        $second = $this->person('second@acme.test', $acme->id);
        $sara = $this->person('sara@acme.test', $acme->id, 'sales');
        $stranger = $this->person('stranger@other.test', $other->id, 'sales');

        // a user: switch off, reset password
        $this->actingAs($boss)->put("/team/{$sara->id}", ['is_active' => 0])->assertRedirect();
        $this->assertFalse($sara->fresh()->is_active);
        $this->actingAs($boss)->put("/team/{$sara->id}", ['password' => 'Brandnew123'])->assertRedirect();
        $this->assertTrue(Hash::check('Brandnew123', $sara->fresh()->password));

        // an admin cannot make someone an admin, change another admin, or touch himself
        $this->actingAs($boss)->put("/team/{$sara->id}", ['role' => 'admin'])->assertRedirect();
        $this->assertSame('sales', $sara->fresh()->role);
        $this->actingAs($boss)->put("/team/{$second->id}", ['is_active' => 0])->assertForbidden();
        $this->actingAs($boss)->delete("/team/{$second->id}")->assertForbidden();
        $this->actingAs($boss)->delete("/team/{$boss->id}")->assertForbidden();

        // another business's people do not exist for this admin
        $this->actingAs($boss)->put("/team/{$stranger->id}", ['is_active' => 0])->assertNotFound();
        $this->actingAs($boss)->delete("/team/{$stranger->id}")->assertNotFound();
        $this->assertTrue($stranger->fresh()->is_active);

        // removing a user
        $this->actingAs($boss)->delete("/team/{$sara->id}")->assertRedirect(route('team.index'));
        $this->assertNull(User::withoutGlobalScope('tenant')->find($sara->id));
    }

    public function test_a_business_always_keeps_one_active_admin(): void
    {
        $acme = $this->business();
        $only = $this->person('boss@acme.test', $acme->id);
        $owner = $this->person('owner@eziline.test', 1, 'admin', true);

        $this->actingAs($owner)->withSession(['acting_tenant_id' => $acme->id])->put("/team/{$only->id}", ['is_active' => 0])->assertSessionHasErrors('member');
        $this->actingAs($owner)->withSession(['acting_tenant_id' => $acme->id])->put("/team/{$only->id}", ['role' => 'sales'])->assertSessionHasErrors('member');
        $this->actingAs($owner)->withSession(['acting_tenant_id' => $acme->id])->delete("/team/{$only->id}")->assertSessionHasErrors('member');
        $this->assertSame('admin', $only->fresh()->role);
        $this->assertNotNull(User::withoutGlobalScope('tenant')->find($only->id));
    }

    public function test_the_super_admin_enters_a_business_works_inside_it_and_leaves(): void
    {
        $acme = $this->business();
        $this->lead('Eziline Prospect', 1);
        $this->lead('Acme Prospect', $acme->id);
        $owner = $this->person('owner@eziline.test', 1, 'admin', true);

        $this->actingAs($owner)->get('/leads')->assertOk()->assertSee('Eziline Prospect')->assertDontSee('Acme Prospect');

        $this->actingAs($owner)->post("/tenants/{$acme->id}/enter")->assertRedirect(route('dashboard'));
        $page = $this->actingAs($owner)->get('/leads')->assertOk();
        $page->assertSee('Acme Prospect')->assertDontSee('Eziline Prospect');
        $page->assertSee('You are inside')->assertSee('Acme Realty');

        // inside, the super admin can add an admin to that business
        $this->actingAs($owner)->post('/team', ['name' => 'Ann Admin', 'email' => 'ann@acme.test', 'password' => 'Welcome123', 'role' => 'admin'])->assertRedirect();
        $ann = User::withoutGlobalScope('tenant')->where('email', 'ann@acme.test')->firstOrFail();
        $this->assertSame([$acme->id, 'admin'], [$ann->tenant_id, $ann->role]);
        $this->assertSame(0, $this->as(1, fn () => User::where('email', 'ann@acme.test')->count()), 'she is not in Eziline');

        $this->actingAs($owner)->post('/tenants/leave')->assertRedirect(route('tenants.index'));
        $this->actingAs($owner)->get('/leads')->assertSee('Eziline Prospect')->assertDontSee('Acme Prospect')->assertDontSee('You are inside');
    }

    public function test_only_a_suspended_business_is_removed_only_with_its_name_and_never_the_first(): void
    {
        $acme = $this->business();
        $owner = $this->person('owner@eziline.test', 1, 'admin', true);
        $this->actingAs($owner);

        $this->delete("/tenants/{$acme->id}", ['confirm_name' => 'Acme Realty'])->assertSessionHasErrors('remove'); // not suspended
        $acme->update(['status' => 'suspended']);
        $this->delete("/tenants/{$acme->id}", ['confirm_name' => 'acme'])->assertSessionHasErrors('remove');       // wrong name
        $this->assertNotNull(Tenant::find($acme->id));
        $this->delete('/tenants/1', ['confirm_name' => 'Eziline'])->assertStatus(422);
        $this->assertNotNull(Tenant::find(1));
    }

    public function test_removing_a_business_deletes_all_its_data_and_nothing_of_the_others(): void
    {
        $acme = $this->business();
        $keep = $this->business('Keep Me');
        $owner = $this->person('owner@eziline.test', 1, 'admin', true);
        $boss = $this->person('boss@acme.test', $acme->id);
        $this->person('boss@keep.test', $keep->id);
        $this->lead('Eziline Prospect', 1);
        $this->lead('Keep Prospect', $keep->id);
        $acmeLead = $this->lead('Acme Prospect', $acme->id);
        $this->as($acme->id, fn () => OutreachSetting::current());
        $this->as($keep->id, fn () => OutreachSetting::current());
        DB::table('notifications')->insert(['id' => \Illuminate\Support\Str::uuid(), 'type' => 'x', 'notifiable_type' => User::class, 'notifiable_id' => $boss->id, 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        // (the audit trail of the removal itself lands in the first business, so audit_logs is left out of the comparison)
        $before = fn (int $t) => collect(array_diff(Tenant::OWNED_TABLES, ['audit_logs']))->mapWithKeys(fn ($tbl) => [$tbl => DB::table($tbl)->where('tenant_id', $t)->count()])->filter()->all();
        $keepBefore = $before($keep->id);
        $firstBefore = $before(1);
        $this->assertGreaterThan(0, array_sum($before($acme->id)));

        $acme->update(['status' => 'suspended']);
        $this->actingAs($owner)->delete("/tenants/{$acme->id}", ['confirm_name' => 'Acme Realty'])->assertRedirect(route('tenants.index'));

        $this->assertNull(Tenant::find($acme->id));
        $this->assertSame([], $before($acme->id), 'no row of the removed business is left in any table');
        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $boss->id)->count());
        $this->assertSame($keepBefore, $before($keep->id), "another business's data is untouched");
        $this->assertSame($firstBefore, $before(1));
        $this->assertNotNull(Lead::withoutGlobalScope('tenant')->where('company_id', '!=', $acmeLead->company_id)->first());
        $this->assertSame(1, \App\Models\AuditLog::withoutGlobalScope('tenant')->where('action', 'tenant_removed')->count());
    }

    public function test_every_model_that_belongs_to_a_business_is_listed_for_removal(): void
    {
        $missing = [];
        foreach (glob(app_path('Models/*.php')) as $file) {
            if (!str_contains(file_get_contents($file), 'use BelongsToTenant;')) {
                continue;
            }
            $class = 'App\\Models\\' . basename($file, '.php');
            $table = (new $class)->getTable();
            if (!in_array($table, Tenant::OWNED_TABLES, true)) {
                $missing[] = $table;
            }
        }
        $this->assertSame([], $missing, 'a table with tenant_id that removal would leave behind');
    }

    public function test_the_overview_and_the_super_admin_command(): void
    {
        $acme = $this->business();
        $owner = $this->person('owner@eziline.test', 1, 'admin', true);
        $this->person('boss@acme.test', $acme->id);

        $this->actingAs($owner)->get('/tenants')->assertOk()->assertSee('Scheduler')->assertSee('Acme Realty')->assertSee('Super admin')->assertSee('Failed jobs');

        $boss = User::withoutGlobalScope('tenant')->where('email', 'boss@acme.test')->first();
        $this->artisan('leadpilot:super-admin', ['email' => 'boss@acme.test'])->assertSuccessful();
        $this->assertTrue($boss->fresh()->isSuperAdmin());
        $this->artisan('leadpilot:super-admin', ['email' => 'boss@acme.test', '--remove' => true])->assertSuccessful();
        $this->assertFalse($boss->fresh()->isSuperAdmin());
        $this->artisan('leadpilot:super-admin', ['email' => 'owner@eziline.test', '--remove' => true])->assertFailed(); // the only one
        $this->artisan('leadpilot:super-admin', ['email' => 'nobody@x.test'])->assertFailed();
    }

    public function test_a_business_admin_opens_own_records_by_id_and_not_another_businesss(): void
    {
        $acme = $this->business();
        $boss = $this->person('boss@acme.test', $acme->id);
        $mine = $this->lead('Acme Prospect', $acme->id);
        $theirs = $this->lead('Eziline Prospect', 1);

        // route-model binding runs inside the logged-in user's business, not the install's first one
        $this->actingAs($boss)->get("/leads/{$mine->id}")->assertOk()->assertSee('Acme Prospect');
        $this->actingAs($boss)->get("/leads/{$theirs->id}")->assertNotFound();
    }
}
