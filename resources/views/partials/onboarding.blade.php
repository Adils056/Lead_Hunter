@php $steps = \App\Services\Tenancy\Onboarding::steps(); $left = collect($steps)->where('done', false)->count(); @endphp
@if($steps && $left > 0 && auth()->user()?->isAdmin())
<div class="card shadow-sm border-primary mb-4">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="fw-bold mb-0"><i class="bi bi-rocket-takeoff text-primary me-1"></i>Get started <span class="text-muted fs-6 fw-normal">· {{ count($steps) - $left }} of {{ count($steps) }} done</span></h5>
        </div>
        <div class="row g-2">
            @foreach($steps as $i => $s)
                <div class="col-md-3">
                    <a href="{{ $s['url'] }}" class="text-decoration-none">
                        <div class="border rounded p-2 h-100 {{ $s['done'] ? 'bg-success-subtle border-success' : 'bg-light' }}">
                            <div class="fw-semibold text-dark">@if($s['done'])<i class="bi bi-check-circle-fill text-success me-1"></i>@else<span class="badge bg-primary me-1">{{ $i + 1 }}</span>@endif{{ $s['label'] }}</div>
                            <div class="small text-muted">{{ $s['hint'] }}</div>
                        </div>
                    </a>
                </div>
            @endforeach
        </div>
    </div>
</div>
@endif
