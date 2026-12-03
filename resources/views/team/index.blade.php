@extends('layouts.app')
@section('title', 'Team')
@section('content')
@php
    $roleBadge = ['Super admin' => 'bg-dark', 'Admin' => 'bg-primary', 'User' => 'bg-secondary'];
    $me = auth()->user();
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-1"><i class="bi bi-people text-primary me-1"></i>Team @if($tenant)<span class="text-muted fs-6 fw-normal">· {{ $tenant->name }}</span>@endif</h3>
        <p class="text-muted small mb-0">
            <strong>Admins</strong> run the business and its settings. <strong>Users</strong> work the leads and replies, and cannot change settings.
            @if($limit) Your plan allows {{ $limit }} people ({{ $members->count() }} used). @endif
        </p>
    </div>
    <button class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#newMember"><i class="bi bi-person-plus me-1"></i>Add person</button>
</div>

@if($errors->any())
    <div class="alert alert-danger py-2 small">{{ $errors->first() }}</div>
@endif

<div class="collapse {{ $errors->any() && old('email') ? 'show' : '' }} mb-3" id="newMember">
    <form method="POST" action="{{ route('team.store') }}" class="card card-body shadow-sm">
        @csrf
        <div class="row g-2">
            <div class="col-md-3"><label class="form-label small">Name</label><input name="name" value="{{ old('name') }}" class="form-control form-control-sm" required></div>
            <div class="col-md-3"><label class="form-label small">E-mail (their login)</label><input type="email" name="email" value="{{ old('email') }}" class="form-control form-control-sm" required></div>
            <div class="col-md-3"><label class="form-label small">First password</label><input type="password" name="password" class="form-control form-control-sm" autocomplete="new-password" required></div>
            @if($me->isSuperAdmin())
                <div class="col-md-2"><label class="form-label small">Role</label>
                    <select name="role" class="form-select form-select-sm"><option value="sales">User</option><option value="admin">Admin</option></select></div>
            @endif
            <div class="col-md-1 d-flex align-items-end"><button class="btn btn-success btn-sm w-100">Add</button></div>
        </div>
        <div class="form-text">@if($me->isSuperAdmin()) You can add an Admin or a User. @else New people are added as <strong>Users</strong>. Only the LeadPilot owner can make someone an Admin. @endif Share the password with them privately; they can change it in My Profile.</div>
    </form>
</div>

<div class="card shadow-sm">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light"><tr><th>Person</th><th>Role</th><th>Status</th><th>Last login</th><th></th></tr></thead>
            <tbody>
            @foreach($members as $m)
                @php $label = $m->roleLabel(); @endphp
                <tr class="{{ $m->is_active ? '' : 'text-muted' }}">
                    <td><div class="fw-semibold">{{ $m->name }} @if($m->is($me))<span class="badge bg-light text-dark border">you</span>@endif</div><div class="small text-muted">{{ $m->email }}</div></td>
                    <td><span class="badge {{ $roleBadge[$label] }}">{{ $label }}</span></td>
                    <td>{!! $m->is_active ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Switched off</span>' !!}</td>
                    <td class="small">{{ $m->last_login_at?->diffForHumans() ?? 'never' }}</td>
                    <td class="text-end">
                    @if($can($m))
                        <div class="d-flex flex-wrap gap-1 justify-content-end">
                            <form method="POST" action="{{ route('team.update', $m) }}" class="d-flex gap-1">@csrf @method('PUT')
                                <input type="password" name="password" placeholder="New password" class="form-control form-control-sm" style="width:140px" autocomplete="new-password">
                                <button class="btn btn-outline-secondary btn-sm" title="Set this password">Reset</button>
                            </form>
                            <form method="POST" action="{{ route('team.update', $m) }}">@csrf @method('PUT')
                                <input type="hidden" name="is_active" value="{{ $m->is_active ? 0 : 1 }}">
                                <button class="btn btn-outline-{{ $m->is_active ? 'warning' : 'success' }} btn-sm">{{ $m->is_active ? 'Switch off' : 'Switch on' }}</button>
                            </form>
                            @if($me->isSuperAdmin())
                            <form method="POST" action="{{ route('team.update', $m) }}">@csrf @method('PUT')
                                <input type="hidden" name="role" value="{{ $m->role === 'admin' ? 'sales' : 'admin' }}">
                                <button class="btn btn-outline-primary btn-sm">{{ $m->role === 'admin' ? 'Make User' : 'Make Admin' }}</button>
                            </form>
                            @endif
                            <form method="POST" action="{{ route('team.destroy', $m) }}" onsubmit="return confirm('Remove {{ addslashes($m->name) }}? This cannot be undone.')">@csrf @method('DELETE')
                                <button class="btn btn-outline-danger btn-sm"><i class="bi bi-trash"></i></button>
                            </form>
                        </div>
                    @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
