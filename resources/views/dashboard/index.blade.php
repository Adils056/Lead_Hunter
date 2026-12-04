@extends('layouts.app')

@section('title', 'Executive Sales Dashboard')

@section('content')
@include('partials.onboarding')
@php
    // every number on this page opens the list behind it, with the same period / country / service filters applied
    $f = array_filter(['days' => $dateRange !== 'all' ? $dateRange : null, 'country' => $country, 'service' => $service]);
    $L = fn (array $more = []) => route('leads.index', $more + $f);
    $stageKeys = ['New' => 'new', 'Researching' => 'researching', 'Qualified' => 'qualified', 'Review' => 'ready_for_review', 'Contacted' => 'contacted',
        'Replied' => 'replied', 'Meeting' => 'meeting_booked', 'Proposal' => 'proposal_sent', 'Won' => 'won', 'Lost' => 'lost'];
@endphp
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
    <div>
        <h3 class="fw-bold mb-1">Executive Sales Intelligence</h3>
        <p class="text-muted small mb-0">Real-time database analytics, buying signals, and campaign outreach performance.</p>
    </div>

    <!-- Quick Actions -->
    <div class="d-flex align-items-center gap-2">
        <a href="{{ route('leads.import') }}" class="btn btn-sm btn-outline-secondary d-flex align-items-center gap-1">
            <i class="bi bi-file-earmark-arrow-up"></i>
            <span>Import CSV</span>
        </a>
        <a href="{{ route('campaigns.create') }}" class="btn btn-sm btn-primary-lp d-flex align-items-center gap-1">
            <i class="bi bi-plus-circle"></i>
            <span>New Campaign</span>
        </a>
    </div>
</div>

<!-- Filter Bar -->
<div class="card-lp p-3 mb-4">
    <form action="{{ route('dashboard') }}" method="GET" class="row g-2 align-items-center">
        <div class="col-md-3">
            <select name="range" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="7" {{ $dateRange == '7' ? 'selected' : '' }}>Last 7 Days</option>
                <option value="30" {{ $dateRange == '30' ? 'selected' : '' }}>Last 30 Days</option>
                <option value="90" {{ $dateRange == '90' ? 'selected' : '' }}>Last 90 Days</option>
                <option value="all" {{ $dateRange == 'all' ? 'selected' : '' }}>All Time</option>
            </select>
        </div>
        <div class="col-md-3">
            <select name="country" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="">All Target Countries</option>
                @foreach($countriesList as $c)
                    <option value="{{ $c }}" {{ $country == $c ? 'selected' : '' }}>{{ $c }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <select name="service" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="">All Agency Services</option>
                @foreach($servicesList as $slug => $label)
                    <option value="{{ $slug }}" {{ $service == $slug ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3 d-flex gap-2">
            @if($country || $service || $source || $dateRange != '30')
                <a href="{{ route('dashboard') }}" class="btn btn-sm btn-light border text-danger w-100">Reset Filters</a>
            @else
                <button type="submit" class="btn btn-sm btn-light border w-100"><i class="bi bi-funnel me-1"></i>Apply Filters</button>
            @endif
        </div>
    </form>
</div>

<!-- Primary KPI Grid -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="metric-card position-relative" style="cursor:pointer">
            <a href="{{ $L() }}" class="stretched-link" aria-label="Open the list behind this number"></a>
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="metric-label">Total Prospects</div>
                    <div class="metric-val">{{ number_format($totalContacts) }}</div>
                    <div class="small text-muted mt-1">across <a href="{{ route('companies.index') }}" class="position-relative text-muted" style="z-index:2">{{ $totalCompanies }} verified companies</a></div>
                </div>
                <div class="icon-box bg-primary-subtle text-primary">
                    <i class="bi bi-people-fill"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="metric-card position-relative" style="cursor:pointer">
            <a href="{{ $L(['min_score' => \App\Support\ScoreBands::qualified()]) }}" class="stretched-link" aria-label="Open the list behind this number"></a>
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="metric-label">Qualified Leads</div>
                    <div class="metric-val text-success">{{ number_format($qualifiedLeads) }}</div>
                    <div class="small text-muted mt-1"><a href="{{ $L(['min_score' => \App\Support\ScoreBands::high()]) }}" class="badge bg-success-subtle text-success text-decoration-none position-relative" style="z-index:2">{{ $highPriorityLeads }} High Priority</a></div>
                </div>
                <div class="icon-box bg-success-subtle text-success">
                    <i class="bi bi-award-fill"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="metric-card position-relative" style="cursor:pointer">
            <a href="{{ $L(['verification' => \App\Support\EmailStatus::VERIFIED]) }}" class="stretched-link" aria-label="Open the list behind this number"></a>
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="metric-label">Verified Emails</div>
                    <div class="metric-val text-info">{{ number_format($verifiedEmails) }}</div>
                    <div class="small text-muted mt-1">Mailbox confirmed (SMTP probe or Hunter)@if($mxOnlyEmails) · <a href="{{ $L(['verification' => \App\Support\EmailStatus::MX_ONLY]) }}" class="position-relative text-muted" style="z-index:2">{{ number_format($mxOnlyEmails) }} MX-only, unproven</a> @endif</div>
                </div>
                <div class="icon-box bg-info-subtle text-info">
                    <i class="bi bi-patch-check-fill"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="metric-card position-relative" style="cursor:pointer">
            <a href="{{ route('crm.pipeline') }}" class="stretched-link" aria-label="Open the list behind this number"></a>
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="metric-label">Pipeline Value</div>
                    <div class="metric-val text-indigo">${{ number_format($pipelineValue) }}</div>
                    <div class="small text-success mt-1"><i class="bi bi-trophy me-1"></i>${{ number_format($totalDealValue) }} Won</div>
                </div>
                <div class="icon-box bg-warning-subtle text-warning">
                    <i class="bi bi-currency-dollar"></i>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Secondary Delivery & Conversion Grid -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card-lp p-3 text-center position-relative" style="cursor:pointer" title="Every e-mail sent, follow-ups included. Not the number of leads contacted.">
            <a href="{{ route('outbox.index') }}" class="stretched-link" aria-label="Open Sent &amp; Replies"></a>
            <div class="text-muted small fw-semibold text-uppercase">Emails Sent</div>
            <div class="fs-4 fw-bold mt-1 text-dark">{{ $emailsSent }}</div>
            <div class="small text-muted">incl. follow-ups · {{ $runningCampaigns }} campaigns</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card-lp p-3 text-center position-relative" style="cursor:pointer">
            <a href="{{ route('outbox.index') }}" class="stretched-link" aria-label="Open the list behind this number"></a>
            <div class="text-muted small fw-semibold text-uppercase">Delivery Rate</div>
            <div class="fs-4 fw-bold mt-1 text-success">{{ $deliveryRate }}%</div>
            <div class="small text-muted">{{ $emailsDelivered }} Delivered</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card-lp p-3 text-center position-relative" style="cursor:pointer">
            <a href="{{ route('outbox.index') }}" class="stretched-link" aria-label="Open the list behind this number"></a>
            <div class="text-muted small fw-semibold text-uppercase">Bounce Rate</div>
            <div class="fs-4 fw-bold mt-1 text-danger">{{ $bounceRate }}%</div>
            <div class="small text-muted">{{ $emailsBounced }} Hard Bounces</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card-lp p-3 text-center position-relative" style="cursor:pointer">
            <a href="{{ route('outbox.index', ['tab' => 'replies']) }}" class="stretched-link" aria-label="Open the list behind this number"></a>
            <div class="text-muted small fw-semibold text-uppercase">Reply Rate</div>
            <div class="fs-4 fw-bold mt-1 text-primary">{{ $replyRate }}%</div>
            <div class="small text-muted">{{ $repliesReceived }} Total Inbound</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card-lp p-3 text-center position-relative" style="cursor:pointer">
            <a href="{{ route('outbox.index', ['tab' => 'replies']) }}" class="stretched-link" aria-label="Open the list behind this number"></a>
            <div class="text-muted small fw-semibold text-uppercase">Positive Replies</div>
            <div class="fs-4 fw-bold mt-1 text-success">{{ $positiveReplies }}</div>
            <div class="small text-success fw-semibold">{{ $positiveReplyRate }}% of Replies</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card-lp p-3 text-center position-relative" style="cursor:pointer">
            <a href="{{ route('crm.pipeline') }}" class="stretched-link" aria-label="Open the list behind this number"></a>
            <div class="text-muted small fw-semibold text-uppercase">Meetings Booked</div>
            <div class="fs-4 fw-bold mt-1 text-purple" style="color: #6366f1;">{{ $meetingsBooked }}</div>
            <div class="small text-muted">{{ $leadToMeetingRate }}% Conversion</div>
        </div>
    </div>
</div>

<!-- Charts & Lead Table Row -->
<div class="row g-4 mb-4">
    <!-- Chart: CRM Pipeline Funnel -->
    <div class="col-lg-7">
        <div class="card-lp p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0">CRM Sales Funnel Distribution</h6>
                <span class="badge bg-light text-secondary border">Live Counts</span>
            </div>
            <div style="height: 280px;">
                <canvas id="pipelineFunnelChart"></canvas>
            </div>
        </div>
    </div>

    <!-- Top Performing Sources -->
    <div class="col-lg-5">
        <div class="card-lp p-4 h-100">
            <h6 class="fw-bold mb-3">Top Lead Discovery Channels</h6>
            <div class="table-responsive">
                <table class="table table-sm table-borderless align-middle">
                    <thead>
                        <tr class="text-muted small border-bottom">
                            <th>Channel</th>
                            <th class="text-center">Leads</th>
                            <th class="text-end">Avg Score</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($sourcePerformance as $src)
                        <tr>
                            <td>
                                <a href="{{ route('leads.index', ['source' => $src->source_name]) }}" class="fw-semibold text-dark text-decoration-none" title="See the leads found through this channel">{{ $src->source_name }} <i class="bi bi-chevron-right small text-muted"></i></a>
                            </td>
                            <td class="text-center">
                                <a href="{{ route('leads.index', ['source' => $src->source_name]) }}" class="badge bg-light text-dark border text-decoration-none">{{ $src->count }}</a>
                            </td>
                            <td class="text-end">
                                <span class="fw-bold {{ $src->avg_score >= \App\Support\ScoreBands::qualified() ? 'text-success' : 'text-primary' }}">{{ round($src->avg_score, 1) }}</span>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="3" class="text-center text-muted py-3">No source performance data logged yet.</td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-3 pt-3 border-top d-flex justify-content-between align-items-center">
                <span class="small text-muted">Cost Per Qualified Lead:</span>
                <span class="fw-bold text-dark">${{ number_format($costPerQualifiedLead, 2) }}</span>
            </div>
        </div>
    </div>
</div>

<!-- Real-time Activity: Signals, Top Leads, Pending Tasks -->
<div class="row g-4">
    <!-- Highest Priority Qualified Leads -->
    <div class="col-lg-6">
        <div class="card-lp p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0">High-Priority Prospects</h6>
                <a href="{{ route('leads.index', ['min_score' => \App\Support\ScoreBands::high()]) }}" class="small text-decoration-none">View All <i class="bi bi-arrow-right"></i></a>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle table-lp">
                    <thead>
                        <tr>
                            <th>Prospect</th>
                            <th>Company</th>
                            <th>Score / stage</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($topLeads as $tl)
                        <tr>
                            <td>
                                <a href="{{ route('leads.show', $tl) }}" class="fw-bold text-dark text-decoration-none">{{ $tl->full_name }}</a>
                                <div class="small text-muted">{{ $tl->job_title ?: 'Role unknown' }}</div>
                                <a href="{{ route('leads.show', $tl) }}#lead-origin" class="text-decoration-none text-primary" style="font-size:.72rem" title="How it got here and why it is a lead"><i class="bi bi-signpost-split me-1"></i>{{ \App\Support\LeadOrigin::oneLine($tl) }}</a>
                            </td>
                            <td>
                                @if($tl->company)<a href="{{ route('companies.show', $tl->company) }}" class="text-dark text-decoration-none">{{ $tl->company->name }}</a>@else<div>Direct</div>@endif
                                <div class="small text-muted">{{ $tl->country }}</div>
                            </td>
                            <td>
                                <span class="badge-lp {{ \App\Support\ScoreBands::badgeClass($tl->overall_score) }}">
                                    {{ $tl->overall_score }} pts
                                </span>
                                <div><a href="{{ route('leads.index', ['stage' => $tl->lifecycle_stage]) }}" class="badge bg-light text-dark border small mt-1 text-decoration-none">{{ ucwords(str_replace('_', ' ', $tl->lifecycle_stage)) }}</a></div>
                            </td>
                            <td class="text-end">
                                <a href="{{ route('leads.show', $tl) }}" class="btn btn-sm btn-light border py-0 px-2"><i class="bi bi-chevron-right"></i></a>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Active Buying Signals -->
    <div class="col-lg-6">
        <div class="card-lp p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0">Recent Buying Intent Signals</h6>
                <a href="{{ route('buying-signals.index') }}" class="small text-decoration-none">All Signals <i class="bi bi-arrow-right"></i></a>
            </div>
            <div class="d-flex flex-column gap-3">
                @forelse($recentSignals as $sig)
                <div class="p-3 rounded border bg-light-subtle">
                    <div class="d-flex justify-content-between align-items-start mb-1">
                        @php $sigUrl = $sig->lead_id ? route('leads.show', $sig->lead_id) . '#lead-origin' : ($sig->company_id ? route('companies.show', $sig->company_id) : route('buying-signals.index')); @endphp
                        <a href="{{ $sigUrl }}" class="text-dark text-decoration-none" style="font-size: 0.9rem;"><strong>{{ $sig->title }}</strong></a>
                        <span class="badge bg-primary-subtle text-primary">{{ $sig->confidence }}% Conf</span>
                    </div>
                    <div class="small text-muted mb-2">{{ Str::limit($sig->evidence_text, 140) }}</div>
                    <div class="d-flex align-items-center gap-2 text-secondary" style="font-size: 0.75rem;">
                        <span><i class="bi bi-building me-1"></i>@if($sig->company)<a href="{{ route('companies.show', $sig->company) }}" class="text-secondary text-decoration-none">{{ $sig->company->name }}</a>@endif</span>
                        <span>•</span>
                        <span><i class="bi bi-tag me-1"></i>{{ $sig->relevant_service }}</span>
                        <span>•</span>
                        <span>{{ $sig->observed_date->diffForHumans() }}</span>
                    </div>
                </div>
                @empty
                <div class="text-center text-muted py-4">No recent signals logged.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
document.addEventListener("DOMContentLoaded", function() {
    const ctx = document.getElementById('pipelineFunnelChart').getContext('2d');
    const stageData = @json($stageCounts);
    const stageKeys = @json($stageKeys);
    const leadsUrl = @json(route('leads.index'));

    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: Object.keys(stageData),
            datasets: [{
                label: 'Active Leads',
                data: Object.values(stageData),
                backgroundColor: [
                    '#94a3b8', '#0ea5e9', '#4f46e5', '#f59e0b',
                    '#38bdf8', '#6366f1', '#10b981', '#a855f7',
                    '#22c55e', '#ef4444'
                ],
                borderRadius: 6,
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            onClick: (evt, items) => {
                if (!items.length) return;
                const key = stageKeys[Object.keys(stageData)[items[0].index]];
                if (key) window.location = leadsUrl + '?stage=' + encodeURIComponent(key);
            },
            onHover: (evt, items) => { evt.native.target.style.cursor = items.length ? 'pointer' : 'default'; },
            plugins: {
                legend: { display: false }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: { precision: 0 }
                },
                x: {
                    grid: { display: false }
                }
            }
        }
    });
});
</script>
@endpush
@endsection
