<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The people of one business. An admin adds users (always plain "User"), switches them off and resets their password.
 * Only the super admin can make someone an admin, and nobody but the super admin can change an admin.
 * Every query here is already limited to the current business (a super admin who entered a business sees that one).
 */
class TeamController extends Controller
{
    protected function authorizeAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user?->isAdmin(), 403);

        return $user;
    }

    /** May $actor change $member? Never oneself; an admin or a super admin only by a super admin; a user by any admin. */
    protected function canManage(User $actor, User $member): bool
    {
        if ($actor->is($member)) {
            return false;
        }
        if ($actor->isSuperAdmin()) {
            return !$member->isSuperAdmin();
        }

        return !$member->isSuperAdmin() && $member->role !== 'admin';
    }

    protected function limit(): ?int
    {
        $limit = Tenant::find(app(TenantContext::class)->id())?->limits['users'] ?? null;

        return $limit ? (int) $limit : null;
    }

    public function index(Request $request)
    {
        $actor = $this->authorizeAdmin($request);
        $members = User::orderByRaw("case when role = 'admin' then 0 else 1 end")->orderBy('name')->get();

        return view('team.index', [
            'members' => $members,
            'can' => fn (User $m) => $this->canManage($actor, $m),
            'limit' => $this->limit(),
            'tenant' => Tenant::find(app(TenantContext::class)->id()),
        ]);
    }

    public function store(Request $request)
    {
        $actor = $this->authorizeAdmin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'regex:/[A-Za-z]/', 'regex:/\d/'],
            'role' => ['nullable', Rule::in(['admin', 'sales'])],
        ], ['password.regex' => 'The password must contain at least one letter and one number.']);

        if (!$actor->isSuperAdmin() && ($limit = $this->limit()) && User::count() >= $limit) {
            return back()->withInput()->withErrors(['email' => "This plan allows {$limit} people. Ask LeadPilot support to upgrade."]);
        }
        // an admin's new person is always a plain User; only the super admin can add another admin
        $role = $actor->isSuperAdmin() && ($data['role'] ?? null) === 'admin' ? 'admin' : 'sales';

        $member = User::create(['name' => $data['name'], 'email' => strtolower($data['email']), 'password' => $data['password'], 'role' => $role, 'is_active' => true]);
        AuditLog::record('team_member_added', $member, null, ['role' => $role, 'by' => $actor->email]);

        return redirect()->route('team.index')->with('success', "{$member->name} was added as " . ($role === 'admin' ? 'an Admin' : 'a User') . '.');
    }

    public function update(Request $request, User $member)
    {
        $actor = $this->authorizeAdmin($request);
        abort_unless($this->canManage($actor, $member), 403);
        $data = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            'role' => ['nullable', Rule::in(['admin', 'sales'])],
            'password' => ['nullable', 'string', 'min:8', 'regex:/[A-Za-z]/', 'regex:/\d/'],
        ], ['password.regex' => 'The password must contain at least one letter and one number.']);

        $changes = [];
        if (array_key_exists('is_active', $data) && $data['is_active'] !== null) {
            $changes['is_active'] = (bool) $data['is_active'];
        }
        if (!empty($data['role']) && $actor->isSuperAdmin()) { // only the super admin changes who is an admin
            $changes['role'] = $data['role'];
        }
        if (!empty($data['password'])) {
            $changes['password'] = $data['password'];
        }
        $demoting = $member->role === 'admin' && ($changes['role'] ?? 'admin') !== 'admin';
        $switchingOff = $member->role === 'admin' && ($changes['is_active'] ?? true) === false;
        if (($demoting || $switchingOff) && User::where('role', 'admin')->where('is_active', true)->whereKeyNot($member->id)->count() === 0) {
            return back()->withErrors(['member' => 'A business must keep at least one active admin.']);
        }

        $member->update($changes);
        AuditLog::record('team_member_updated', $member, null, ['fields' => array_keys($changes), 'by' => $actor->email]);

        return redirect()->route('team.index')->with('success', "{$member->name} updated.");
    }

    public function destroy(Request $request, User $member)
    {
        $actor = $this->authorizeAdmin($request);
        abort_unless($this->canManage($actor, $member), 403);
        if ($member->role === 'admin' && User::where('role', 'admin')->where('is_active', true)->whereKeyNot($member->id)->count() === 0) {
            return back()->withErrors(['member' => 'A business must keep at least one active admin.']);
        }

        $name = $member->name;
        try {
            $member->roles()->detach();
            $member->delete();
            $msg = "{$name} was removed.";
        } catch (QueryException) {
            // their name is on work that must keep its history: switch the login off instead
            $member->update(['is_active' => false]);
            $msg = "{$name} has work on record, so the login was switched off instead of deleted.";
        }
        AuditLog::record('team_member_removed', null, ['name' => $name, 'email' => $member->email], ['by' => $actor->email]);

        return redirect()->route('team.index')->with('success', $msg);
    }
}
