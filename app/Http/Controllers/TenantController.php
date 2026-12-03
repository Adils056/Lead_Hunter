<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CampaignRecipient;
use App\Models\Lead;
use App\Models\OutreachSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The SaaS owner's screen: the businesses (tenants) that use LeadPilot, their plan and status, and a new business with
 * its first admin. Billing is manual for now: the owner sets the plan and when it is paid until.
 */
class TenantController extends Controller
{
    public const PLANS = ['internal' => 'Internal', 'trial' => 'Trial', 'starter' => 'Starter', 'growth' => 'Growth', 'scale' => 'Scale'];

    /** Default limits per plan; a tenant's own `limits` override them. */
    public const PLAN_LIMITS = [
        'internal' => ['users' => 50, 'emails_per_day' => 200],
        'trial' => ['users' => 2, 'emails_per_day' => 10],
        'starter' => ['users' => 3, 'emails_per_day' => 25],
        'growth' => ['users' => 10, 'emails_per_day' => 75],
        'scale' => ['users' => 30, 'emails_per_day' => 200],
    ];

    protected function authorizeOwner(Request $request): void
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
    }

    public function index(Request $request)
    {
        $this->authorizeOwner($request);
        $all = fn (string $model) => $model::withoutGlobalScope('tenant');
        $count = fn (string $model, ?callable $q = null) => ($q ? $q($all($model)) : $all($model))->selectRaw('tenant_id, count(*) c')->groupBy('tenant_id')->pluck('c', 'tenant_id');

        return view('tenants.index', [
            'tenants' => Tenant::orderBy('id')->get(),
            'users' => $count(User::class),
            'leads' => $count(Lead::class),
            'emailed' => $count(CampaignRecipient::class, fn ($q) => $q->whereNotNull('sent_at')),
            'plans' => self::PLANS,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:tenants,name'],
            'plan' => ['required', Rule::in(array_keys(self::PLANS))],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
            'owner_password' => ['required', 'string', 'min:8', 'regex:/[A-Za-z]/', 'regex:/\d/'],
        ], ['owner_password.regex' => 'The password must contain at least one letter and one number.']);

        $slug = \Illuminate\Support\Str::slug($data['name']) ?: 'business';
        for ($i = 2; Tenant::where('slug', $slug)->exists(); $i++) {
            $slug = \Illuminate\Support\Str::slug($data['name']) . '-' . $i;
        }
        $tenant = Tenant::create(['name' => $data['name'], 'slug' => $slug, 'plan' => $data['plan'], 'owner_email' => strtolower($data['owner_email']),
            'status' => $data['plan'] === 'trial' ? 'trial' : 'active', 'trial_ends_at' => $data['plan'] === 'trial' ? now()->addDays(14) : null,
            'limits' => self::PLAN_LIMITS[$data['plan']] ?? null]);

        app(TenantContext::class)->run($tenant->id, function () use ($tenant, $data) {
            // the business starts in dry-run mode: nothing is sent until it connects its own mailbox and is switched on
            OutreachSetting::current();
            $admin = new User(['name' => $data['owner_name'], 'email' => strtolower($data['owner_email']), 'password' => $data['owner_password'],
                'role' => 'admin', 'is_active' => true]);
            $admin->tenant_id = $tenant->id; // not mass-assignable
            $admin->save();
        });
        AuditLog::record('tenant_created', $tenant, null, ['name' => $tenant->name, 'plan' => $tenant->plan, 'by' => $request->user()->email]);

        return redirect()->route('tenants.index')->with('success', "{$tenant->name} was created. Its admin can log in with {$data['owner_email']}.");
    }

    public function update(Request $request, Tenant $tenant)
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'status' => ['required', Rule::in(Tenant::STATUSES)],
            'plan' => ['required', Rule::in(array_keys(self::PLANS))],
            'paid_until' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        abort_if($tenant->id === app(TenantContext::class)->defaultId() && $data['status'] === 'suspended', 422, 'The first tenant (Eziline) cannot be suspended.');

        $old = $tenant->only(['status', 'plan', 'paid_until']);
        $tenant->update(['status' => $data['status'], 'plan' => $data['plan'], 'paid_until' => $data['paid_until'] ?? null, 'notes' => $data['notes'] ?? null,
            'limits' => self::PLAN_LIMITS[$data['plan']] ?? $tenant->limits]);
        AuditLog::record('tenant_updated', $tenant, $old, ['status' => $tenant->status, 'plan' => $tenant->plan, 'by' => $request->user()->email]);

        return redirect()->route('tenants.index')->with('success', "{$tenant->name} updated.");
    }
}
