<?php

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Services\CampaignDeliveryService;
use App\Services\LeadScoringService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;


/*
| SaaS: tenant work runs once for every active tenant (business). tenantSchedule('leadpilot:x --limit=5') is
| Schedule::command() for each tenant in turn: it runs `leadpilot:each-tenant 'leadpilot:x --limit=5'`, which calls the
| command with --tenant=ID. With one tenant (Eziline only) nothing changes.
*/
if (!function_exists('tenantSchedule')) {
    function tenantSchedule(string $command)
    {
        return Schedule::command('leadpilot:each-tenant', [$command]);
    }
}

Artisan::command('leadpilot:each-tenant {run : The command line to run for every active tenant}', function () {
    $line = (string) $this->argument('run');
    $exit = 0;
    foreach (\App\Models\Tenant::scheduledIds() as $id) {
        $this->line("== tenant {$id}: {$line}");
        $exit |= (int) app(\App\Support\Tenancy\TenantContext::class)->run($id, fn () => Artisan::call($line . ' --tenant=' . $id, [], $this->output));
    }

    return $exit;
})->purpose('Run one command for every active tenant (used by the scheduler)');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/**
 * Dispatch due outreach emails across running campaigns with quota compliance.
 */
Artisan::command('leadpilot:dispatch-campaigns', function (CampaignDeliveryService $deliveryService) {
    $this->info("Scanning running campaigns for scheduled outreach recipients...");

    $campaigns = Campaign::where('status', 'running')
        ->where('emergency_stopped', false)
        ->where('is_autopilot', false) // v4: autopilot campaigns are sent only by SequenceEngine (guards, window, caps)
        ->get();

    if ($campaigns->isEmpty()) {
        $this->comment("No active campaigns currently running.");
        return 0;
    }

    $totalDispatched = 0;

    foreach ($campaigns as $campaign) {
        $this->line("Processing campaign: {$campaign->name} (Limit: {$campaign->sent_today}/{$campaign->daily_limit})");

        if (!$campaign->canSendToday()) {
            $this->warn("  Daily limit reached for '{$campaign->name}'. Skipping remaining recipients until tomorrow.");
            continue;
        }

        // 'queued' = held by yesterday's daily quota; it is approved work and must go out once due (it used to be stranded)
        $recipients = $campaign->recipients()->with('lead')
            ->whereIn('status', ['approved', 'queued'])
            ->where(function ($q) {
                $q->whereNull('scheduled_at')
                  ->orWhere('scheduled_at', '<=', now());
            })
            // sent_today belongs to last_sent_date: on a new day the whole limit is free (it used to stay at 0 for ever)
            ->limit(max(0, $campaign->daily_limit - ($campaign->last_sent_date?->isToday() ? $campaign->sent_today : 0)))
            ->get();

        $sequence = app(\App\Services\Outreach\SequenceEngine::class);
        foreach ($recipients as $recipient) {
            // SQA bug 5: the same rules as autopilot — the prospect's own working hours, one conversation per company
            if (!$sequence->inSendingWindow(null, $recipient->lead)) {
                continue; // stays approved; goes out when the prospect's working day starts
            }
            if ($why = $sequence->companyConflict($recipient)) {
                $this->line("  [HELD] Recipient #{$recipient->id}: {$why}");
                continue;
            }
            $success = $deliveryService->dispatchRecipient($recipient, true); // scheduled send = automated (dry-run enforced)
            if ($success) {
                $totalDispatched++;
                $this->info("  [SENT] Dispatched email to {$recipient->lead->email}");
            } else {
                $this->warn("  [SKIPPED] Recipient #{$recipient->id} ({$recipient->status}): {$recipient->error_message}");
            }

            if (!$campaign->canSendToday()) {
                break;
            }
        }
    }

    $this->info("Campaign dispatch cycle complete. Total sent: {$totalDispatched}");
    return 0;
})->purpose('Dispatch scheduled outreach emails across running campaigns');

/**
 * Run 100-point scoring algorithm across all pending or unscored leads.
 */
Artisan::command('leadpilot:score-leads {--force : Re-score all leads even if already scored}', function (LeadScoringService $scoringService) {
    $force = $this->option('force');
    $query = Lead::query();

    if (!$force) {
        $query->whereNull('scored_at');
    }

    $leads = $query->get();
    $this->info("Evaluating " . $leads->count() . " leads using 100-point explainable scoring engine...");

    $bar = $this->output->createProgressBar($leads->count());
    $bar->start();

    $scoredCount = 0;
    foreach ($leads as $lead) {
        $scoringService->evaluateLead($lead);
        $scoredCount++;
        $bar->advance();
    }

    $bar->finish();
    $this->newLine();
    $this->info("Scoring complete. {$scoredCount} leads evaluated.");
    return 0;
})->purpose('Evaluate leads against the 100-point transparent scoring algorithm');

/**
 * Execute free-first automated lead discovery across configured adapters.
 */
Artisan::command('leadpilot:discover {source? : Adapter slug (google_places, uk_contracts_finder, ats_watchlist, apollo_orgs, public_job_demand) or blank for all configured}', function (\App\Services\Discovery\DiscoveryManager $discoveryManager) {
    $sourceSlug = $this->argument('source');

    if ($sourceSlug) {
        $this->info("Running lead discovery for source: {$sourceSlug}...");
        $result = $discoveryManager->runDiscovery($sourceSlug);

        $this->table(
            ['Source', 'Found', 'New Companies', 'New Leads', 'New Signals', 'Duplicates', 'Success?'],
            [[
                $result->sourceName,
                $result->totalFound,
                $result->newCompaniesCount,
                $result->newLeadsCount,
                $result->newSignalsCount,
                $result->duplicatesCount,
                $result->isSuccess() ? 'YES' : 'NO'
            ]]
        );

        if (!empty($result->errors)) {
            foreach ($result->errors as $err) {
                $this->error("  [ERROR] {$err}");
            }
        }
    } else {
        $this->info("Running automated free-first discovery across all registered active sources...");
        $results = $discoveryManager->runAllActive();

        $rows = [];
        foreach ($results as $res) {
            $rows[] = [
                $res->sourceName,
                $res->totalFound,
                $res->newCompaniesCount,
                $res->newLeadsCount,
                $res->newSignalsCount,
                $res->duplicatesCount,
                $res->isSuccess() ? 'YES' : 'NO'
            ];
        }

        $this->table(
            ['Source', 'Found', 'New Companies', 'New Leads', 'New Signals', 'Duplicates', 'Success?'],
            $rows
        );
    }

    return 0;
})->purpose('Discover new B2B prospective leads and buying signals via free-first adapters');

/**
 * Run autonomous cycle: discovery -> scoring -> eligibility check -> campaign evaluation.
 */
Artisan::command('leadpilot:autonomous-cycle', function (
    \App\Services\Discovery\DiscoveryManager $discoveryManager,
    \App\Services\LeadScoringService $scoringService,
    \App\Services\CampaignDeliveryService $deliveryService,
    \App\Services\EligibilityGateService $eligibilityGate
) {
    $settings = \App\Models\OutreachSetting::current();
    $this->info("=================================================");
    $this->info("   LeadPilot AI — Autonomous Outreach Cycle");
    $this->info("   Mode: " . strtoupper(str_replace('_', ' ', $settings->mode)));
    $this->info("   Emergency Stop: " . ($settings->isEmergencyStopped() ? 'ENGAGED' : 'OFF'));
    $this->info("=================================================");

    // Step 1: Run Discovery
    $this->line("[1/4] Running free-first lead discovery...");
    $discoveryResults = $discoveryManager->runAllActive();
    $totalNewLeads = 0;
    foreach ($discoveryResults as $res) {
        $totalNewLeads += $res->newLeadsCount;
    }
    $this->info("      Discovered {$totalNewLeads} new prospective leads.");

    // Step 2: Score Leads
    $this->line("[2/4] Scoring unscored leads with 100-point transparent engine...");
    $unscoredLeads = \App\Models\Lead::whereNull('scored_at')->get();
    foreach ($unscoredLeads as $lead) {
        $scoringService->evaluateLead($lead);
    }
    $this->info("      Scored {$unscoredLeads->count()} leads.");

    // Step 3: Check Active Campaigns & Draft Recipients
    $this->line("[3/4] Evaluating running campaigns for eligible outreach prospects...");
    $runningCampaigns = \App\Models\Campaign::where('status', 'running')->where('is_autopilot', false)
        ->where('emergency_stopped', false)
        ->get();

    $totalDrafted = 0;
    foreach ($runningCampaigns as $cmp) {
        $drafted = $deliveryService->buildCampaignDrafts($cmp);
        $totalDrafted += $drafted;
    }
    $this->info("      Created {$totalDrafted} new campaign recipient drafts.");

    // Step 4: Dispatch Cycle with 10-Point Eligibility Gate
    $this->line("[4/4] Evaluating and dispatching approved outreach recipients...");

    if ($settings->isEmergencyStopped()) {
        $this->warn("      EMERGENCY STOP is active. Dispatches halted.");
        return 0;
    }

    if ($settings->isDryRun()) {
        $this->comment("      DRY-RUN MODE is active. No emails dispatched (safe simulation).");
        return 0;
    }

    if (!$settings->isWithinSendingWindow()) {
        $this->comment("      Outside configured sending window ({$settings->sending_window_start} - {$settings->sending_window_end} {$settings->sending_timezone}). Postponing send.");
        return 0;
    }

    $dispatchedCount = 0;
    foreach ($runningCampaigns as $campaign) {
        if (!$campaign->canSendToday()) {
            continue;
        }

        $recipients = $campaign->recipients()
            ->where('status', 'approved')
            ->where(function ($q) {
                $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', now());
            })
            ->limit($campaign->daily_limit - $campaign->sent_today)
            ->get();

        foreach ($recipients as $recipient) {
            $dispatched = $deliveryService->dispatchRecipient($recipient, true);
            if ($dispatched) {
                $dispatchedCount++;
                $this->info("      [SENT] Outreach email dispatched to: {$recipient->lead->email}");
            } else {
                $this->line("      [HELD] Recipient #{$recipient->id} ({$recipient->status}): {$recipient->error_message}");
            }

            if (!$campaign->canSendToday()) {
                break;
            }
        }
    }

    $this->info("Autonomous cycle complete. Total sent: {$dispatchedCount}");
    return 0;
})->purpose('Execute full automated cycle: discovery, scoring, eligibility checks, and outreach');

/*
|--------------------------------------------------------------------------
| Scheduled Background Tasks
|--------------------------------------------------------------------------
*/
// v4: superseded by AutopilotCycleJob (policy, approvals, budgets, incidents). Command kept for manual use.
// Schedule::command('leadpilot:autonomous-cycle')->everyFifteenMinutes()->withoutOverlapping();
tenantSchedule('leadpilot:dispatch-campaigns')->everyTenMinutes()->withoutOverlapping(15); // a lock left by a killed run expires (default is 24 h)
tenantSchedule('leadpilot:score-leads')->hourly()->withoutOverlapping(60);
// v4: discovery is allocated by the autopilot (SearchAllocator); manual: php artisan leadpilot:discover
// Schedule::command('leadpilot:discover')->twiceDaily(9, 15)->withoutOverlapping();


/*
|--------------------------------------------------------------------------
| Lead Hunting Engine v3 commands
|--------------------------------------------------------------------------
*/
Artisan::command('leadpilot:hunt {icp? : ICP profile id (blank = all active)} {--no-audit : Skip website audits}', function (\App\Services\Hunting\LeadHuntService $hunter) {
    $q = \App\Models\IcpProfile::where('is_active', true);
    if ($id = $this->argument('icp')) {
        $q = \App\Models\IcpProfile::whereKey($id);
    }
    foreach ($q->get() as $icp) {
        $this->info("Hunting: {$icp->name}");
        foreach ($hunter->hunt($icp, null, !$this->option('no-audit')) as $run) {
            $this->line(sprintf('  %-22s %-9s found=%d new_leads=%d excluded=%d est=$%.2f %s', $run->source_slug, $run->status, $run->total_found, $run->new_leads, $run->excluded, $run->estimated_cost_cents / 100, implode(' | ', (array) $run->errors)));
        }
    }
})->purpose('Run lead hunts for Ideal Customer Profiles');

Artisan::command('leadpilot:audit {company : Company id}', function (\App\Services\Audit\WebsiteAuditService $audits, \App\Services\LeadScoringService $scoring) {
    $company = \App\Models\Company::findOrFail($this->argument('company'));
    $audit = $audits->audit($company);
    foreach ($company->leads as $lead) {
        $scoring->evaluateLead($lead->fresh());
    }
    $this->info("Audit #{$audit->id} {$audit->status} — opportunity {$audit->opportunity_score}/100");
    $this->line($audit->summary);
})->purpose('Run an evidence-based website audit for one company');

Artisan::command('leadpilot:find-people {--limit=40 : Companies to re-audit} {--seconds=240 : Stop after this many seconds}', function (\App\Services\Audit\WebsiteAuditService $audits, \App\Services\LeadScoringService $scoring) {
    // Re-audit companies that only have a shared inbox (or nothing) so their team / about pages are read for named
    // decision-makers. Companies already read with the current people crawl are skipped.
    $deadline = microtime(true) + (int) $this->option('seconds');
    $companies = \App\Models\Company::where('status', '<>', 'archived')->whereNotNull('website')
        ->whereHas('leads', fn ($q) => $q->whereIn('contact_status', ['generic_inbox', 'needs_enrichment']))
        ->whereDoesntHave('leads', fn ($q) => $q->where('contact_status', 'identified'))
        // JSON operators, not LIKE: MySQL stores JSON as {"key": value} (with a space), SQLite as written
        ->whereDoesntHave('websiteAudits', fn ($q) => $q->where('contacts_found->people_crawl', '>=', \App\Services\Audit\WebsiteAuditService::PEOPLE_CRAWL_VERSION))
        // any attempt in the last 7 days counts (as in the autopilot): a site that errors is not retried every run
        ->whereDoesntHave('websiteAudits', fn ($q) => $q->where('created_at', '>=', now()->subDays(7)))
        // closest to "email now" first: companies with a rung-B lead, then the best score
        ->withExists(['leads as one_fix_away' => fn ($q) => $q->where('win_tier', 'B')])
        ->withMax('leads', 'overall_score')->orderByDesc('one_fix_away')->orderByDesc('leads_max_overall_score')
        ->limit((int) $this->option('limit'))->get();

    $done = $withPeople = $named = 0;
    foreach ($companies as $c) {
        if (microtime(true) > $deadline) {
            break;
        }
        $before = $c->leads()->where('contact_status', 'identified')->count();
        try {
            $audit = $audits->audit($c);
        } catch (\Throwable $e) {
            // record the attempt so this company waits 7 days instead of being retried (and failing) every run
            \App\Models\WebsiteAudit::create(['company_id' => $c->id, 'url' => mb_substr((string) $c->website, 0, 500), 'status' => 'failed',
                'summary' => 'Audit failed: ' . mb_substr($e->getMessage(), 0, 200), 'audited_at' => now()]);
            $this->line("  {$c->id} {$c->name}: " . mb_substr($e->getMessage(), 0, 80));
            continue;
        }
        $done++;
        $people = $audit->contacts_found['people'] ?? [];
        $added = $c->leads()->where('contact_status', 'identified')->count() - $before;
        $withPeople += $people ? 1 : 0;
        $named += $added;
        foreach ($c->leads()->get() as $lead) {
            $scoring->evaluateLead($lead);
        }
        if ($people) {
            $this->line("  {$c->id} {$c->name}: " . implode('; ', array_map(fn ($p) => $p['name'] . ' (' . $p['role'] . ')' . ($p['email'] ? ' ' . $p['email'] : ''), $people)) . ($added ? "  → {$added} named contact(s)" : ''));
        }
    }
    $this->info("Re-audited {$done} of {$companies->count()} companies: {$withPeople} list decision-makers, {$named} new named contact(s) with their own published email.");
})->purpose('Read team / about pages of shared-inbox companies for named decision-makers (never guesses an email)');

Artisan::command('leadpilot:whatsapp-outreach {--limit= : Messages this run (default WHATSAPP_PER_RUN)}', function (\App\Services\Outreach\WhatsappOutreach $wa) {
    // One WhatsApp per business with its website report as a PDF (off unless WHATSAPP_OUTREACH=true; see WhatsappOutreach)
    $r = $wa->run($this->option('limit') !== null ? (int) $this->option('limit') : null);
    if ($r['blocked']) {
        $this->line('Not sending: ' . $r['blocked']);

        return 0;
    }
    foreach (array_slice($r['skipped'], 0, 10) as $s) {
        $this->line("  skipped {$s}");
    }
    $this->info("WhatsApp: {$r['sent']} sent, {$r['queued_for_approval']} waiting for approval, {$r['failed']} refused by the gateway; " . $wa->sentToday() . ' today.');
    if ($r['sent'] + $r['queued_for_approval'] + $r['failed'] === 0) {
        // nothing went out: show where the leads dropped out, so the reason is never a guess
        $this->line('Why nothing was sent: ' . collect($r['funnel'])->map(fn ($n, $k) => str_replace('_', ' ', $k) . " {$n}")->implode(', '));
    }
})->purpose('Send one WhatsApp per business with its free website report (PDF), within caps and the prospect\'s working hours');

Artisan::command('leadpilot:whatsapp-webhook-url', function () {
    // Paste this into EZIMK → My Devices → Edit → Webhook Url, so replies and STOP requests reach LeadPilot
    $this->line(\App\Services\Outreach\WhatsappInbox::webhookUrl());
})->purpose('The URL to paste into EZIMK (device → Webhook Url) for incoming WhatsApp replies');

Artisan::command('leadpilot:whatsapp-reclassify {--dry-run : Show what would change without changing it}', function () {
    // Messages stored as replies before LeadPilot recognised them: automatic greetings, away messages, a business's own
    // adverts, and "this number changed". The lead moved to "replied" and an "answer now" task was made. Put those back.
    $rows = [];
    $dry = (bool) $this->option('dry-run');
    $Inbox = \App\Services\Outreach\WhatsappInbox::class;
    $changed = [];
    foreach (\App\Models\WhatsappInboundMessage::with('lead.company')->where('action', 'reply')->orderBy('id')->get() as $in) {
        $kind = $Inbox::isWrongNumber($in->body) ? 'wrong_number'
            : ($Inbox::isAutoReply($in->body) ? 'auto_reply' : null);
        if (!$kind) {
            continue;
        }
        $changed[$in->id] = $kind;
        $lead = $in->lead;
        $reset = $lead && $lead->lifecycle_stage === 'replied'
            && !\App\Models\WhatsappInboundMessage::where('lead_id', $lead->id)->where('action', 'reply')->whereKeyNot($in->id)->get()
                ->contains(fn ($o) => !isset($changed[$o->id]) && !$Inbox::isWrongNumber($o->body) && !$Inbox::isAutoReply($o->body))
            && !\App\Models\InboundReply::where('lead_id', $lead->id)->get(['category', 'classification'])
                ->contains(fn ($x) => !in_array($x->category ?? $x->classification, \App\Support\OutreachMetrics::NOT_A_REPLY, true));
        if (!$dry) {
            $in->update(['action' => $kind]);
            if ($reset) {
                $lead->forceFill(['lifecycle_stage' => 'contacted'])->save();
                \App\Models\Task::where('lead_id', $lead->id)->where('title', 'Replied on WhatsApp: answer now')->where('status', 'pending')->delete();
            }
        }
        $rows[] = [$lead?->company?->name ?? '–', $kind === 'wrong_number' ? 'wrong number' : 'automatic', mb_substr((string) preg_replace('/\s+/', ' ', (string) $in->body), 0, 60), $reset ? 'replied → contacted' : 'unchanged'];
    }
    $this->table(['Business', 'Now counted as', 'Message', 'Lead stage'], $rows);
    $this->info(($dry ? 'Would re-mark ' : 'Re-marked ') . count($rows) . ' message(s) that were not real replies.' . ($dry ? ' Run without --dry-run to apply.' : ' Run leadpilot:win-ladder to refresh the rungs.'));
})->purpose('Re-check stored WhatsApp replies and undo the ones that were automatic messages or wrong numbers');

Artisan::command('leadpilot:whatsapp-forget-others {--dry-run : Count what would be removed}', function () {
    // Personal chats the gateway forwarded before LeadPilot stopped storing them: messages from numbers it never wrote
    // to, and copies of messages sent from the phone. Replies in conversations LeadPilot started are never touched.
    $q = \App\Models\WhatsappInboundMessage::whereIn('action', ['unmatched', 'ignored'])->whereNull('whatsapp_message_id');
    $n = (clone $q)->count();
    if ($this->option('dry-run')) {
        $this->info("{$n} message(s) from other numbers would be removed.");

        return 0;
    }
    $q->delete();
    $this->info("Removed {$n} message(s) from other numbers.");
})->purpose('Remove stored WhatsApp messages that do not belong to a LeadPilot conversation (personal chats)');

Artisan::command('leadpilot:whatsapp-referrals {--dry-run : List what would be contacted without sending}', function (\App\Services\Outreach\WhatsappReferral $referral) {
    // Replies stored before LeadPilot acted on them that carry an e-mail address or number: contact them now (each once)
    $rows = [];
    foreach (\App\Models\WhatsappInboundMessage::with('lead.company')->whereIn('action', ['reply', 'auto_reply'])->whereNotNull('lead_id')->oldest()->get() as $in) {
        $found = \App\Services\Outreach\WhatsappReferral::extract($in->body);
        if (!$found['emails'] && !$found['phones']) {
            continue;
        }
        $done = $referral->handle($in, $in->lead, (bool) $this->option('dry-run')); // the dry run makes the same checks, sends nothing
        if (!$this->option('dry-run') && $done) {
            \App\Models\AuditLog::record('whatsapp_referral', $in->lead, null, ['inbound_id' => $in->id, 'done' => $done]);
        }
        $rows[] = [$in->lead?->company?->name ?? '–', implode(' ', $done)];
    }
    $this->table(['Business', 'Result'], $rows);
    $this->info(count($rows) . ' reply(ies) with an address or number.');
})->purpose('Contact the e-mail addresses and numbers prospects gave in WhatsApp replies stored earlier (each once)');

Artisan::command('leadpilot:build-reports {--limit=20 : Companies to build} {--seconds=300 : Stop after this many seconds} {--ai : Add the AI summary (uses the AI budget)}', function (\App\Services\Audit\WebsiteReportService $reports) {
    // The free website & competitor report goes into the first e-mail as a link, so build it ahead of time for the
    // companies closest to an e-mail (rungs A and B), from audits already done. No AI unless --ai: the report reads
    // well without it, and the AI budget stays for drafting.
    $deadline = microtime(true) + (int) $this->option('seconds');
    $companies = \App\Models\Company::where('status', '<>', 'archived')->whereNotNull('industry_group')->whereNotNull('country')
        ->where('website_audited_at', '>=', now()->subDays(30))
        ->whereHas('leads', fn ($q) => $q->whereIn('win_tier', ['A', 'B']))
        ->whereDoesntHave('websiteReports', fn ($q) => $q->where('created_at', '>=', now()->subDays(30)))
        ->withExists(['leads as ready_now' => fn ($q) => $q->where('win_tier', 'A')])->withMax('leads', 'overall_score')
        ->orderByDesc('ready_now')->orderByDesc('leads_max_overall_score')->limit((int) $this->option('limit'))->get();
    $built = $shareable = 0;
    foreach ($companies as $c) {
        if (microtime(true) > $deadline) {
            break;
        }
        try {
            $r = $reports->generate($c, null, 15, (bool) $this->option('ai'));
        } catch (\Throwable $e) {
            $this->line("  {$c->id} {$c->name}: " . mb_substr($e->getMessage(), 0, 80));
            continue;
        }
        $built++;
        $shareable += $r->isShareable() ? 1 : 0;
    }
    $this->info("Built {$built} report(s); {$shareable} compare with at least one local competitor and will be linked in the first e-mail.");
})->purpose('Build website & competitor reports for the leads closest to an e-mail, so the e-mail can link them');

Artisan::command('leadpilot:address-inboxes', function (\App\Services\LeadScoringService $scoring) {
    // Shared-inbox leads whose company's own site names a decision-maker get addressed to that person, from audits
    // already on file (no web requests). New audits do this as they run; this fills in the ones done before.
    $companies = \App\Models\Company::whereHas('leads', fn ($q) => $q->where('contact_status', 'generic_inbox')->whereNull('attention_name'))
        ->whereHas('websiteAudits', fn ($q) => $q->whereJsonLength('contacts_found->people', '>', 0))->with('latestCompletedWebsiteAudit')->lazy(200);
    $leads = 0;
    foreach ($companies as $c) {
        $n = \App\Services\Audit\WebsiteAuditService::addressSharedInbox($c, (array) ($c->latestCompletedWebsiteAudit?->contacts_found['people'] ?? []));
        if ($n) {
            $leads += $n;
            $c->leads()->where('contact_status', 'generic_inbox')->get()->each(fn ($l) => $scoring->evaluateLead($l));
        }
    }
    $this->info("Addressed {$leads} shared-inbox lead(s) to a named decision-maker and re-scored them.");
})->purpose('Address info@ leads to the owner / director named on the company website (no guessed e-mails)');

Artisan::command('leadpilot:reaudit-shells {--seconds=300 : Stop after this many seconds}', function (\App\Services\Audit\WebsiteAuditService $audits, \App\Services\LeadScoringService $scoring) {
    // Audits taken from a tiny forwarding / JavaScript-only page (under 4 KB) reported gaps the real site may not have.
    // Re-run them: the audit now follows the redirect, or records "no content" and claims nothing.
    $deadline = microtime(true) + (int) $this->option('seconds');
    $ids = \App\Models\WebsiteAudit::where('status', 'completed')->where('page_size_bytes', '<', 4096)->distinct()->pluck('company_id');
    $out = [];
    foreach (\App\Models\Company::whereIn('id', $ids)->get() as $c) {
        if (microtime(true) > $deadline) {
            break;
        }
        $latest = $c->latestWebsiteAudit;
        if (!$latest || $latest->status !== 'completed' || $latest->page_size_bytes >= 4096
            || ($latest->contacts_found['people_crawl'] ?? 0) >= \App\Services\Audit\WebsiteAuditService::PEOPLE_CRAWL_VERSION) {
            continue; // already re-audited by the current audit code
        }
        try {
            $a = $audits->audit($c);
        } catch (\Throwable $e) {
            continue;
        }
        foreach ($c->leads()->get() as $lead) {
            $scoring->evaluateLead($lead);
        }
        $out[$a->status] = ($out[$a->status] ?? 0) + 1;
        $this->line("  {$c->id} {$c->name}: {$latest->page_size_bytes} bytes → {$a->status}" . ($a->status === 'completed' ? " ({$a->final_url}, opportunity {$a->opportunity_score})" : ''));
    }
    $this->info('Re-audited ' . array_sum($out) . ' of ' . $ids->count() . ' tiny-page audits: ' . json_encode($out));
})->purpose('Re-audit companies whose audit came from a tiny redirect / JavaScript-only page');

Artisan::command('leadpilot:find-websites {--limit=60 : Companies to try} {--seconds=600 : Stop after this many seconds}', function (\App\Services\Enrichment\WebsiteFinder $finder, \App\Services\Audit\WebsiteAuditService $audits, \App\Services\LeadScoringService $scoring) {
    // Companies listed without a website cannot be audited, so they never reach the ladder's email rungs. Find the
    // site (own e-mail domain, then name + country domain), keep it only with proof, then audit it right away: the
    // audit reads the contact / team pages, which is where the inbox and the decision-maker are found.
    $deadline = microtime(true) + (int) $this->option('seconds');
    $companies = \App\Models\Company::where('status', '<>', 'archived')->whereNull('website')->whereHas('leads')
        ->withMax('leads', 'overall_score')
        ->orderByRaw('CASE WHEN incorporated_on IS NOT NULL THEN 0 ELSE 1 END') // newly incorporated businesses first: they need a site now
        ->orderByDesc('leads_max_overall_score')->orderByDesc('id')
        ->lazy(200); // walk past companies already tried this month (cache), instead of stalling on the same top rows

    $done = $found = $audited = 0;
    $outcomes = [];
    foreach ($companies as $c) {
        if (microtime(true) > $deadline || $done >= (int) $this->option('limit')) {
            break;
        }
        if (\Illuminate\Support\Facades\Cache::has("website_finder:tried:{$c->id}")) {
            continue;
        }
        $done++;
        $r = $finder->find($c);
        \Illuminate\Support\Facades\Cache::put("website_finder:tried:{$c->id}", $r['outcome'], now()->addDays(30));
        if ($r['outcome'] === 'found' && ($why = \App\Support\ChainBrand::reason($c->name, \App\Models\Company::normalizeDomain($r['website']), $r['website']))) {
            $r['outcome'] = 'chain';
            $this->line("  {$c->id} {$c->name}: {$r['website']} is a chain ({$why}); not kept");
        }
        $outcomes[$r['outcome']] = ($outcomes[$r['outcome']] ?? 0) + 1;
        if ($r['outcome'] !== 'found') {
            continue;
        }
        $found++;
        $c->update(['website' => $r['website'], 'domain' => $c->domain ?: \App\Models\Company::normalizeDomain($r['website'])]);
        \App\Models\DataProvenance::record($c, ['website' => $r['website']], 'website_finder', $r['website'], 'crawl', 80);
        $this->line("  {$c->id} {$c->name}: {$r['website']} ({$r['evidence']})");
        if (microtime(true) < $deadline) {
            try {
                $audits->audit($c->fresh());
                $audited++;
            } catch (\Throwable $e) {
                $this->line('    audit: ' . mb_substr($e->getMessage(), 0, 80));
            }
            foreach ($c->leads()->get() as $lead) {
                $scoring->evaluateLead($lead);
            }
        }
    }
    $this->info("Tried {$done} companies without a website: {$found} found and kept, {$audited} audited. " . json_encode($outcomes));
})->purpose('Find the website of companies listed without one (kept only with proof: own e-mail domain, name in title, or phone on page)');

Artisan::command('leadpilot:weekly-review {--no-notify : Print only}', function (\App\Services\Outreach\WeeklyReview $review) {
    $r = $review->build();
    $this->info('Weekly review ' . $r['from']->timezone(config('leadpilot.timezone'))->format('j M') . ' – ' . $r['end']->timezone(config('leadpilot.timezone'))->format('j M'));
    $this->table(['Activity', 'Count'], collect($r['activity'])->map(fn ($v, $k) => [str_replace('_', ' ', $k), $v])->values()->all());
    $this->table(['Kind of lead', 'Sent', 'Replied', 'Reply %', 'Benchmark %', 'Verdict', 'In A/B'], collect($r['segments'])->map(fn ($s) => [
        $s['label'], $s['sent'], $s['replied'], $s['reply_rate'] ?? '–', $s['benchmark_reply'], str_replace('_', ' ', $s['verdict']), $s['ready']])->all());
    $this->line('Focus: ' . $r['focus']);
    if (!$this->option('no-notify')) {
        app(\App\Services\Autopilot\Notifier::class)->notifyRole('admin', [
            'title' => 'Weekly review: ' . $r['activity']['replies'] . ' replies, ' . $r['activity']['interested'] . ' interested',
            'priority' => 'normal', 'what' => $review->summary($r),
            'why' => 'The Monday review: decide where to focus outreach this week.',
            'recommended' => $r['focus'], 'url' => route('autopilot.weekly'), 'role' => 'admin',
        ], 'weekly-review:' . $r['end']->format('o-W'));
    }
})->purpose('The Monday review: sends, replies, own success rate per kind of lead vs benchmark, lead-pool growth, focus');

Artisan::command('leadpilot:english-names {--limit=300 : Companies to try} {--seconds=600 : Stop after this many seconds} {--dry-run : Show, change nothing}', function (\App\Services\Enrichment\WebsiteFinder $finder) {
    // Map sources list many Pakistani / Gulf businesses only in Urdu or Arabic script. Take the Latin name the business
    // uses on its own website (schema.org name, site name, or a title part matching its domain); keep the original
    // in local_name. No website yet: the finder tries the company's own e-mail domain and phone first. Never guessed.
    $deadline = microtime(true) + (int) $this->option('seconds');
    $fetcher = new \App\Services\Audit\SafeFetcher((string) config('leadpilot.sources.website_crawler.user_agent'), 10);
    $dry = (bool) $this->option('dry-run');
    $companies = \App\Models\Company::where('status', '<>', 'archived')->whereNull('local_name')->orderByDesc('id')->get(['id', 'name', 'website', 'domain', 'country', 'city', 'public_email', 'public_phone'])
        ->reject(fn ($c) => \App\Support\EnglishName::isLatin($c->name))->values();
    $done = $renamed = $sites = 0;
    foreach ($companies as $c) {
        if (microtime(true) > $deadline || $done >= (int) $this->option('limit')) {
            break;
        }
        if (\Illuminate\Support\Facades\Cache::has("english_name:tried:{$c->id}")) {
            continue;
        }
        $done++;
        $website = $c->website;
        if (!$website) {
            $r = $finder->find($c); // e-mail domain / phone proof only: a non-Latin name gives no name guesses
            if ($r['outcome'] === 'found') {
                $website = $r['website'];
                $sites++;
                if (!$dry) {
                    $c->update(['website' => $website, 'domain' => $c->domain ?: \App\Models\Company::normalizeDomain($website)]);
                    \App\Models\DataProvenance::record($c, ['website' => $website], 'website_finder', $website, 'crawl', 80);
                }
            }
        }
        $english = null;
        if ($website && \App\Services\Enrichment\WebsiteFinder::isOwnSite($website)) { // a linktr.ee page names Linktree, not the salon
            try {
                [$res, $final] = $fetcher->fetch(rtrim($website, '/') . '/');
                $english = $res->successful() ? \App\Support\EnglishName::fromHtml((string) $res->body(), parse_url($final, PHP_URL_HOST)) : null;
            } catch (\Throwable) {
                $english = null;
            }
        }
        if (!$dry) {
            \Illuminate\Support\Facades\Cache::put("english_name:tried:{$c->id}", $english ? 'renamed' : 'none', now()->addDays(30));
        }
        if (!$english) {
            continue;
        }
        $renamed++;
        $this->line("  {$c->id} {$c->name} → {$english}" . ($website !== $c->website ? "  (site found: {$website})" : ''));
        if ($dry) {
            continue;
        }
        $old = $c->name;
        $c->update(['name' => $english, 'local_name' => $old]);
        \App\Models\DataProvenance::record($c, ['name' => $english], 'company_website', $website, 'crawl', 85);
        // the honest labels of unnamed contacts carry the company name ("<name> — general inbox")
        foreach ($c->leads()->where(fn ($q) => $q->where('full_name', 'like', '%— general inbox')->orWhere('full_name', 'like', '%— contact unknown'))->get() as $lead) {
            if (str_starts_with((string) $lead->full_name, $old)) {
                $lead->update(['full_name' => $english . mb_substr($lead->full_name, mb_strlen($old))]);
            }
        }
    }
    $left = $companies->count() - $renamed;
    $this->info(($dry ? '[dry run] ' : '') . "Tried {$done} of {$companies->count()} non-Latin names: {$renamed} took the English name from their own website ({$sites} websites found on the way); {$left} keep the local name.");
})->purpose('Give Urdu / Arabic-script company names the English name the business uses on its own website (original kept)');

Artisan::command('leadpilot:radar {--days=7 : Look back this many days}', function (\App\Services\Radar\RadarService $radar) {
    // Buyer's Radar: people asking for software work on Hacker News (official free search API), classified hot / warm.
    try {
        $r = $radar->scanHackerNews((int) $this->option('days'));
        $this->info("Hacker News: {$r['seen']} posts read, {$r['added']} new buyer post(s) on the radar.");
    } catch (\Throwable $e) {
        $this->warn('Hacker News scan failed: ' . mb_substr($e->getMessage(), 0, 160));
    }
    $closed = \App\Models\RadarItem::where('status', 'new')->whereHas('signal', fn ($q) => $q->whereNotNull('expiry_date')->where('expiry_date', '<', now()->toDateString()))->update(['status' => 'dismissed']);
    $this->line("Closed tenders taken off the radar: {$closed}");
})->purpose("Buyer's Radar: scan public forums for buying intent and retire closed items");

Artisan::command('leadpilot:fresh-businesses {--days=14 : Incorporated in the last N days} {--limit=300} {--domains=200 : Domain ages to check}', function (\App\Services\Discovery\FreshBusinessService $fresh) {
    // Newly started businesses: UK incorporations (Companies House) and companies whose own domain is under a year old (RDAP).
    $r = $fresh->importUkIncorporations((int) $this->option('days'), (int) $this->option('limit'));
    $r['error'] ? $this->warn('Companies House: ' . $r['error']) : $this->info("Companies House: {$r['seen']} new companies read, {$r['companies']} added, {$r['signals']} new-business signal(s).");
    $d = $fresh->checkDomainAges((int) $this->option('domains'));
    $this->info("Domain ages: {$d['checked']} checked, {$d['fresh']} registered within the last year.");
})->purpose('Find newly started businesses: new UK companies and fresh domains');

Artisan::command('leadpilot:ai-keys', function () {
    // Set the AI model keys from the server's terminal: the owner's recommended list is added, each service's key is
    // asked once (typed hidden, never echoed or logged) and applied to its models, then one model per service is tested.
    $added = \App\Models\AiProvider::addRecommended();
    $this->info("AI model list ready ({$added} added). Paste each key and press Enter; press Enter alone to skip a service.");
    $chain = app(\App\Services\Sales\AiProviderChain::class);
    $rows = [];
    foreach (\App\Models\AiProvider::PRESETS as $slug => $preset) {
        $models = \App\Models\AiProvider::where('base_url', $preset['base_url'])->orderBy('priority')->get();
        if ($models->isEmpty()) {
            continue;
        }
        $key = trim((string) $this->secret("{$preset['label']} key ({$models->count()} model(s))"));
        if ($key === '') {
            continue;
        }
        $perModel = $models->count() > 1 && !$this->confirm("Use this {$preset['label']} key for all {$models->count()} models?", true);
        foreach ($models as $m) {
            $k = $key;
            if ($perModel) {
                $own = trim((string) $this->secret("Key for {$m->model} (Enter = the same {$preset['label']} key)"));
                $k = $own !== '' ? $own : $key;
            }
            $m->forceFill(['api_key' => $k, 'is_active' => !in_array($m->model, \App\Models\AiProvider::OFF_IN_OWNER_LIST, true),
                'cooldown_until' => null, 'last_status' => null, 'last_error' => null])->save();
        }
        $probe = $models->first(fn ($m) => $m->fresh()->is_active) ?? $models->first();
        $r = $chain->test($probe->fresh());
        $rows[] = [$preset['label'], $probe->model, $r['ok'] ? 'OK' : 'FAILED', mb_substr($r['message'], 0, 70), $r['ms'] . ' ms'];
    }
    if ($rows) {
        $this->table(['Service', 'Tested model', 'Result', 'Detail', 'Time'], $rows);
    }
    $this->info('On: ' . \App\Models\AiProvider::where('is_active', true)->count() . ' model(s). See Settings → AI Models.');
})->purpose('Set the AI model keys (hidden input) for the recommended list and test each service');

Artisan::command('leadpilot:find-emails {--limit=40 : Companies to try} {--seconds=240 : Stop after this many seconds}', function (\App\Services\Enrichment\EmailFinder $finder, \App\Services\EmailVerificationService $verifier, \App\Services\LeadScoringService $scoring) {
    // Decision-makers named on a company's own site but with no published address: try the common patterns on the
    // company's mail server and keep one only when that mailbox is accepted and a random one is not (no mail is sent).
    $deadline = microtime(true) + (int) $this->option('seconds');
    $companies = \App\Models\Company::where('status', '<>', 'archived')->whereNotNull('domain')
        ->whereDoesntHave('leads', fn ($q) => $q->where('contact_status', 'identified'))
        ->whereHas('websiteAudits', fn ($q) => $q->whereJsonLength('contacts_found->people', '>', 0))
        ->with('latestWebsiteAudit')->withMax('leads', 'overall_score')->orderByDesc('leads_max_overall_score')->orderByDesc('id')
        ->lazy(200); // walk past companies already tried this month instead of stalling on the same top rows

    $outcomes = [];
    $done = 0;
    foreach ($companies as $c) {
        if (microtime(true) > $deadline || $done >= (int) $this->option('limit')) {
            break;
        }
        // most senior first (PeopleExtractor rank: owner / founder above directors): up to 3 people, the next only when the server said
        // "no such mailbox" for the previous (catch-all / unreachable answer for one answers for all)
        $people = collect($c->latestWebsiteAudit?->contacts_found['people'] ?? [])->filter(fn ($p) => empty($p['email']))->sortByDesc('rank')->values()->all();
        if (!$people || \Illuminate\Support\Facades\Cache::has("email_finder:tried:{$c->id}")) {
            continue;
        }
        $done++;
        foreach (array_slice($people, 0, 3) as $person) {
            $r = $finder->find($person['first_name'] ?? '', $person['last_name'] ?? '', $c->domain);
            if (!in_array($r['outcome'], ['not_found', 'bad_name'], true)) {
                break;
            }
        }
        \Illuminate\Support\Facades\Cache::put("email_finder:tried:{$c->id}", $r['outcome'], now()->addDays($r['outcome'] === 'cannot_probe' ? 1 : 30));
        $outcomes[$r['outcome']] = ($outcomes[$r['outcome']] ?? 0) + 1;
        if ($r['outcome'] !== 'found') {
            $this->line("  {$c->id} {$c->name}: {$person['name']} → {$r['outcome']}");
            continue;
        }
        $lead = \App\Services\Audit\WebsiteAuditService::namedContact($c, $person, $r['email'], 'Company website + mailbox check', 'smtp_pattern');
        if ($lead) {
            $verifier->verifyEmail($lead->email, $lead); // records the proof like every other address
            $scoring->evaluateLead($lead->fresh());
        }
        $this->line("  {$c->id} {$c->name}: {$person['name']} ({$person['role']}) → {$r['email']} ✓");
    }
    $this->info("Tried {$done} companies: " . json_encode($outcomes) . '  (found = mailbox accepted; catch_all / cannot_probe = no proof, nothing kept)');
})->purpose('Find the mailbox of website-named decision-makers by pattern + SMTP check (kept only when proven)');

Artisan::command('leadpilot:places-purge {--days= : Override retention days}', function () {
    // Google Maps Platform terms: only place_id may be stored indefinitely. Remove Places-sourced
    // field values older than the retention window unless a different source has since confirmed them.
    $days = (int) ($this->option('days') ?: config('leadpilot.sources.google_places.retention_days', 30));
    $cutoff = now()->subDays($days);
    $purged = 0;
    $rows = \App\Models\DataProvenance::where('source', 'google_places')->where('collected_at', '<', $cutoff)
        ->where('subject_type', (new \App\Models\Company())->getMorphClass())->get()->groupBy('subject_id');
    foreach ($rows as $companyId => $fields) {
        $company = \App\Models\Company::find($companyId);
        if (!$company) {
            continue;
        }
        $clear = [];
        foreach ($fields as $p) {
            $confirmedElsewhere = \App\Models\DataProvenance::where('subject_type', $p->subject_type)->where('subject_id', $companyId)
                ->where('field', $p->field)->where('source', '!=', 'google_places')->exists();
            if (!$confirmedElsewhere && in_array($p->field, ['public_phone', 'public_address', 'google_rating', 'google_review_count', 'business_status', 'city', 'industry', 'website', 'domain'], true)
                && (string) $company->{$p->field} === (string) $p->value) {
                $clear[$p->field] = null;
            }
        }
        if ($clear) {
            $company->update($clear);
            $purged += count($clear);
        }
        \App\Models\DataProvenance::whereIn('id', $fields->pluck('id'))->delete();
    }
    // Lead phone numbers copied from Places
    $leadRows = \App\Models\DataProvenance::where('source', 'google_places')->where('collected_at', '<', $cutoff)
        ->where('subject_type', (new \App\Models\Lead())->getMorphClass())->where('field', 'phone')->get();
    foreach ($leadRows as $p) {
        $lead = \App\Models\Lead::find($p->subject_id);
        if ($lead && (string) $lead->phone === (string) $p->value) {
            $lead->update(['phone' => null]);
            $purged++;
        }
        $p->delete();
    }
    $this->info("Purged {$purged} Google Places field value(s) older than {$days} days (place_id kept).");
})->purpose('Enforce Google Places content retention');

tenantSchedule('leadpilot:places-purge')->dailyAt('03:10')->timezone(config('leadpilot.timezone', 'Asia/Karachi'));

Artisan::command('leadpilot:go-autonomous {--live : Also switch outreach mode to live (otherwise it stays as it is)}', function (\App\Services\Hunting\AutoMarketService $market, \App\Services\Autopilot\AutonomyPolicyService $policy) {
    // One switch for "find the market, qualify, and send on its own", with the guardrails kept on.
    $settings = \App\Models\OutreachSetting::current();
    $countries = array_keys((array) config('leadpilot.auto_market.countries', []));
    $settings->update([
        'allowed_countries' => $countries,
        'require_verified_email' => true,
        'allow_mx_only' => false,
        'allow_shared_inbox' => true, // local businesses publish one inbox (info@); tender contacts stay excluded
        'max_daily_sends' => max(1, (int) config('leadpilot.autopilot.max_first_touch_per_day', 25)),
        // an emergency stop is a person's decision: it is lifted in Settings → Outreach Engine, never by this command
    ] + ($this->option('live') ? ['mode' => 'live', 'activated_at' => now()] : []));
    foreach (['discovery.free', 'enrichment.audit', 'enrichment.verify_email', 'scoring.run', 'drafting.ai', 'outreach.first_touch', 'outreach.follow_up'] as $action) {
        $policy->set($action, 'automatic');
    }
    \App\Models\Campaign::where('is_autopilot', true)->update(['require_approval' => false]);
    $sync = $market->sync();
    \Illuminate\Support\Facades\Cache::put('auto_market_synced', now()->toIso8601String(), now()->addDay());
    $settings->refresh();

    $this->table(['Setting', 'Value'], [
        ['Target countries', implode(', ', $countries)],
        ['Auto Market profiles', "{$sync['active']} active ({$sync['created']} new)"],
        ['First email', 'automatic (Win Ladder rung A, sendable email only, suppression always honoured)'],
        ['First emails per day', $settings->firstTouchCap() . ' now, ' . (int) config('leadpilot.autopilot.max_first_touch_per_day', 25) . ' after the warm-up'],
        ['Outreach mode', $settings->mode],
    ]);
    if ($settings->mode !== 'live') {
        $this->warn('Mode is still ' . $settings->mode . ': leads are found, verified, scored and drafted, but nothing is sent. Run again with --live when ready.');
    }
    if ($settings->isEmergencyStopped()) {
        $this->warn('The emergency stop is ON and stays on: nothing is sent until an admin lifts it in Settings → Outreach Engine.');
    }

    return 0;
})->purpose('Fully autonomous mode: auto-build targets, verify, score and send first emails within the guardrails');

Artisan::command('leadpilot:status', function (\App\Services\Outreach\SequenceEngine $sequence) {
    // One-screen answer to "is everything working right now?": each stage of the pipeline with PASS / WARN / FAIL.
    $rows = [];
    $bad = 0;
    $add = function (string $status, string $stage, string $detail) use (&$rows, &$bad) {
        $bad += $status === 'FAIL' ? 1 : 0;
        $rows[] = [$status === 'PASS' ? '<info>PASS</info>' : ($status === 'FAIL' ? '<error>FAIL</error>' : "<comment>{$status}</comment>"), $stage, $detail];
    };
    $beat = fn (string $c) => \App\Models\SystemHeartbeat::where('component', $c)->first();
    $ago = fn ($t) => $t ? $t->diffForHumans() : 'never';
    $health = fn (string $p) => \App\Models\ProviderHealth::where('provider', $p)->first();
    $settings = \App\Models\OutreachSetting::current();
    $tz = config('leadpilot.timezone');

    foreach (['scheduler' => [5, 'Cron (scheduler)'], 'queue_worker' => [15, 'Queue worker'], 'autopilot' => [35, 'Autopilot cycle']] as $c => [$max, $label]) {
        $hb = $beat($c);
        $fresh = $hb && $hb->beat_at->gt(now()->subMinutes($max));
        $stepsOk = $c !== 'autopilot' || ($hb->meta['ok'] ?? false);
        $detail = 'last run ' . $ago($hb?->beat_at) . ($c === 'autopilot' && $hb && !$stepsOk ? ' — a step failed: php artisan leadpilot:autopilot' : '');
        $started = $c === 'autopilot' ? $beat('autopilot_started') : null;
        if ($started && (!$hb || $started->beat_at->gt($hb->beat_at))) {
            $at = $beat('autopilot_step')?->meta['step'] ?? null;
            $detail .= ' · a cycle started ' . $ago($started->beat_at) . ' has not finished' . ($at ? " (last step: {$at})" : '')
                . ($started->beat_at->lt(now()->subMinutes(20)) ? ' (killed by the host?) — php artisan leadpilot:autopilot --unlock' : '');
        }
        $add($fresh && $stepsOk ? 'PASS' : 'FAIL', $label, $detail);
    }

    $new24 = \App\Models\Lead::where('created_at', '>=', now()->subDay())->count();
    $add($new24 > 0 ? 'PASS' : 'WARN', 'Discovery', "{$new24} new lead(s) in 24 h · " . \App\Models\Lead::count() . ' total · ' . \App\Models\IcpProfile::where('is_active', true)->count() . ' active target profile(s)');

    $checked24 = \App\Models\Lead::where('last_verified_at', '>=', now()->subDay())->count();
    $byStatus = \App\Models\Lead::whereNotNull('email')->selectRaw('email_verification_status s, count(*) n')->groupBy('s')->pluck('n', 's');
    $add($checked24 > 0 || ($byStatus[\App\Support\EmailStatus::UNVERIFIED] ?? 0) === 0 ? 'PASS' : 'WARN', 'Email check',
        "{$checked24} checked in 24 h · " . $byStatus->map(fn ($n, $st) => \App\Support\EmailStatus::label($st) . " {$n}")->implode(', '));

    $rungA = \App\Models\Lead::where('win_tier', 'A')->whereIn('email_verification_status', \App\Support\EmailStatus::sendableStatuses($settings))->count();
    $add($rungA > 0 ? 'PASS' : 'WARN', 'Ready to email (rung A)', "{$rungA} lead(s)" . ($rungA ? '' : ' — normal in the first hours; leads need audit + verified email + score'));

    $modeOk = $settings->mode === 'live' && !$settings->isEmergencyStopped();
    $add($modeOk ? 'PASS' : 'WARN', 'Outreach mode', $settings->mode . ($settings->isEmergencyStopped() ? ' · EMERGENCY STOP ON' : '') . ' · first emails today cap ' . $settings->firstTouchCap());

    $sentToday = \App\Models\CampaignRecipient::where('sent_at', '>=', now($tz)->startOfDay()->utc())->count();
    $failedToday = \App\Models\CampaignRecipient::where('status', 'failed')->where('updated_at', '>=', now($tz)->startOfDay()->utc())->count();
    // each e-mail leaves inside its prospect's own working hours (their country's time zone and working days)
    $queued = \App\Models\CampaignRecipient::with('lead.company')->where('status', 'approved')->whereHas('campaign', fn ($q) => $q->where('is_autopilot', true))->limit(200)->get();
    $openNow = $queued->filter(fn ($r) => $sequence->inSendingWindow(null, $r->lead))->count();
    $window = $openNow > 0;
    $sentRecent = \App\Models\CampaignRecipient::where('sent_at', '>=', now()->subHours(2))->exists();
    $overdue = $queued->filter(fn ($r) => (!$r->scheduled_at || $r->scheduled_at->lt(now()->subHour())) && $sequence->inSendingWindow(null, $r->lead))->isNotEmpty();
    $stalled = $modeOk && $overdue && !$sentRecent && $sentToday < $settings->firstTouchCap();
    $add($failedToday ? 'FAIL' : ($stalled ? 'WARN' : 'PASS'), 'Sending',
        "{$sentToday} sent today" . ($failedToday ? " · {$failedToday} FAILED" : '') . " · {$queued->count()} queued: {$openNow} inside the prospect's working hours now, "
        . ($queued->count() - $openNow) . ' waiting for theirs');

    $sent7 = \App\Models\CampaignRecipient::where('sent_at', '>=', now()->subDays(7))->count();
    $bounced7 = \App\Models\CampaignRecipient::where('status', 'bounced')->where('updated_at', '>=', now()->subDays(7))->count();
    $rate = $sent7 ? round(100 * $bounced7 / $sent7, 1) : 0;
    $add($rate > 5 ? 'FAIL' : ($rate > 2 ? 'WARN' : 'PASS'), 'Bounce rate (7 d)', "{$rate}% ({$bounced7} of {$sent7})" . ($rate > 5 ? ' — press Emergency Stop and check the leads' : ''));

    $smtp = $health('smtp');
    $add($smtp && $smtp->consecutive_failures === 0 ? 'PASS' : ($smtp ? 'FAIL' : 'WARN'), 'SMTP (sending)', $smtp ? 'last OK ' . $ago($smtp->last_success_at) . ($smtp->consecutive_failures ? " · {$smtp->consecutive_failures} failure(s): " . mb_substr((string) $smtp->last_error, 0, 80) : '') : 'never tested: php artisan leadpilot:mail-test <admin email>');

    if (config('leadpilot.imap.enabled')) {
        $imap = $health('imap');
        $fresh = $imap && $imap->last_success_at && $imap->last_success_at->gt(now()->subHour()) && $imap->consecutive_failures === 0;
        $add($fresh ? 'PASS' : 'FAIL', 'Reply sync (IMAP)', 'last OK ' . $ago($imap?->last_success_at) . ' · ' . \App\Models\InboundReply::where('created_at', '>=', now()->subDays(7))->count() . ' repl(ies) in 7 d');
    } else {
        $add('WARN', 'Reply sync (IMAP)', 'off — replies are not read, so follow-ups are held until it is set up');
    }

    $open = \App\Models\Incident::where('status', 'open')->latest()->get();
    $add($open->isEmpty() ? 'PASS' : 'WARN', 'Open incidents', $open->isEmpty() ? 'none' : $open->count() . ': ' . mb_substr($open->pluck('title')->implode('; '), 0, 100));

    $this->table(['Status', 'Stage', 'Detail'], $rows);
    $bad ? $this->error("{$bad} stage(s) FAILING — fix those first.") : $this->info('No failures. WARN lines are expected while leads are still being built up or outside the sending window.');

    return $bad ? 1 : 0;
})->purpose('One-screen PASS/WARN/FAIL status of every pipeline stage');

Artisan::command('leadpilot:reverify-emails {--status=mx_only : Comma-separated statuses to re-check} {--limit=200}', function (\App\Services\EmailVerificationService $verifier) {
    // P0-3 follow-up: re-runs the verification waterfall (cache bypassed) for leads whose mailbox was never proven.
    $statuses = array_values(array_intersect(array_map('trim', explode(',', (string) $this->option('status'))), \App\Support\EmailStatus::ALL));
    if ($statuses === []) {
        $this->error('No valid status given. Use: ' . implode(', ', \App\Support\EmailStatus::ALL));

        return 1;
    }
    $leads = \App\Models\Lead::whereIn('email_verification_status', $statuses)->whereNotNull('email')->where('email', '!=', '')
        ->orderBy('last_verified_at')->limit(max(1, (int) $this->option('limit')))->get();
    $tally = [];
    foreach ($leads as $lead) {
        $status = $verifier->verifyEmail($lead->email, $lead, null, fresh: true)['status'];
        $tally[$status] = ($tally[$status] ?? 0) + 1;
    }
    $this->info('Re-verified ' . $leads->count() . ' lead(s): ' . ($tally ? collect($tally)->map(fn ($n, $s) => \App\Support\EmailStatus::label($s) . " {$n}")->implode(', ') : 'nothing to do') . '.');

    return 0;
})->purpose('Re-run e-mail verification for leads whose mailbox was never proven (default: MX-only)');
// v4: replaced by the autopilot discovery step (learns which ICP x source to search).
// Schedule::command('leadpilot:hunt')->weeklyOn(1, '06:00')->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| v4 Autopilot commands
|--------------------------------------------------------------------------
*/
Artisan::command('leadpilot:autopilot {--dry-run : Plan only; no searches, sends or writes} {--unlock : Clear a cycle lock left behind by a killed run, then run}', function (\App\Services\Autopilot\AutopilotRunner $runner) {
    if ($this->option('unlock')) {
        \Illuminate\Support\Facades\Cache::lock(\App\Services\Autopilot\AutopilotRunner::LOCK)->forceRelease();
        $this->warn('Cycle lock cleared.');
    }
    $res = $runner->run((bool) $this->option('dry-run'));
    $this->line(json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
})->purpose('Run one autopilot cycle (discover, enrich, score, outreach, follow-ups, replies, monitoring)');

Artisan::command('leadpilot:doctor', function (\App\Services\Autopilot\HealthService $health) {
    $rows = array_map(fn ($c) => [strtoupper($c['status']), $c['label'], mb_substr($c['detail'], 0, 90), mb_substr((string) $c['fix'], 0, 70)], $health->checks());
    $this->table(['Status', 'Check', 'Detail', 'Fix'], $rows);
})->purpose('Setup & health report: environment, queue, scheduler, mail, providers');

Artisan::command('leadpilot:sync-replies', function (\App\Services\Mail\ReplySyncService $svc) {
    $this->line(json_encode($svc->sync(), JSON_PRETTY_PRINT));
})->purpose('Fetch prospect replies and bounces over IMAP');

Artisan::command('leadpilot:heartbeat', function (\App\Services\Autopilot\HealthService $health) {
    $health->beat('scheduler');
    \App\Jobs\QueueHeartbeatJob::dispatch();
})->purpose('Scheduler + queue worker liveness heartbeat');

Artisan::command('leadpilot:approvals-escalate', function (\App\Services\Autopilot\ApprovalService $svc) {
    $this->line(json_encode($svc->processOverdue()));
})->purpose('Escalate overdue approvals and re-notify');

Artisan::command('leadpilot:approval {id} {action : approve|reject|request_info|escalate} {--as= : Email of the deciding user} {--note=}', function (\App\Services\Autopilot\ApprovalService $svc) {
    $user = \App\Models\User::where('email', $this->option('as'))->where('is_active', true)->first();
    if (!$user) {
        $this->error('--as must be the email of an active user (the human who is deciding).');

        return 1;
    }
    $req = $svc->decide(\App\Models\ApprovalRequest::findOrFail($this->argument('id')), $user, $this->argument('action'), ['note' => $this->option('note')]);
    $this->info("Approval #{$req->id}: {$req->status}" . ($req->execution_result ? " — {$req->execution_result}" : ''));
})->purpose('Decide an approval from the command line (as a named human user)');

Artisan::command('leadpilot:validate-live {--icp= : ICP id (default: first active)} {--source= : only this source slug} {--limit=5} {--audits=5} {--pilot-to= : send ONE real test email to this ADMIN address}', function (\App\Services\Autopilot\LiveValidationRunner $runner) {
    $icp = $this->option('icp') ? \App\Models\IcpProfile::find($this->option('icp')) : \App\Models\IcpProfile::where('is_active', true)->orderBy('id')->first();
    $res = $runner->run($icp, ['source' => $this->option('source'), 'limit' => (int) $this->option('limit'), 'audits' => (int) $this->option('audits'), 'pilot_to' => $this->option('pilot-to')], fn ($l) => $this->line($l));
    $icon = ['pass' => '<info>PASS      </info>', 'warn' => '<comment>WARN      </comment>', 'fail' => '<error>FAIL      </error>', 'not_tested' => '<comment>NOT TESTED</comment>'];
    foreach ($res['sections'] as $s) {
        $this->line(($icon[$s['verdict'] ?? 'pass'] ?? $s['verdict']) . '  ' . $s['title'] . " ({$s['ms']} ms)");
    }
    $this->line('Verdicts: ' . json_encode($res['verdicts'] ?? []));
    $this->info('Costs: actual $' . $res['costs']['actual_usd'] . ' · estimated $' . $res['costs']['estimated_usd']);
    $this->info('Report: ' . implode(' and ', $res['report_files'] ?? []));
})->purpose('Run the real-data end-to-end validation and write a report');

// ---- v4 schedule (business timezone)
Schedule::command('leadpilot:heartbeat')->everyMinute()->timezone(config('leadpilot.timezone', 'Asia/Karachi'));
// dispatched at once (not via dispatch(), whose pending dispatch would only fire after the tenant is switched back)
Schedule::call(function () { foreach (\App\Models\Tenant::scheduledIds() as $id) { app(\App\Support\Tenancy\TenantContext::class)->run($id, fn () => app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch(new \App\Jobs\AutopilotCycleJob())); } })->name('autopilot-cycle')->everyFifteenMinutes()->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(20); // shared hosting may kill a run: its lock must not stop autopilot for a day
tenantSchedule('leadpilot:approvals-escalate')->everyThirtyMinutes()->timezone(config('leadpilot.timezone', 'Asia/Karachi'));

Artisan::command('leadpilot:setup', function (\App\Services\Autopilot\HealthService $health) {
    foreach ($health->applyDefaults() as $line) {
        $this->info('• ' . $line);
    }
    $this->call('leadpilot:doctor');
})->purpose('Apply safe recommended defaults and print the setup/health checklist');

Artisan::command('leadpilot:mail-test {to : Your own email address (must be an active admin user)}', function () {
    $to = strtolower(trim($this->argument('to')));
    if (!\App\Models\User::where('email', $to)->where('role', 'admin')->where('is_active', true)->exists()) {
        $this->error("Refused: {$to} is not an active admin user. Test emails only go to your own team.");

        return 1;
    }
    $cfg = config('mail.mailers.smtp');
    $this->line('Mailer: ' . config('mail.default') . " · host {$cfg['host']}:{$cfg['port']} · user " . ($cfg['username'] ?? '—') . ' · password ' . (empty($cfg['password']) ? 'MISSING' : 'set (' . strlen($cfg['password']) . ' chars' . (str_contains($cfg['password'], ' ') ? ', CONTAINS SPACES — remove them' : '') . ')') . ' · from ' . config('mail.from.address'));
    $t = microtime(true);
    try {
        $id = app(\App\Services\Outreach\OutreachMailer::class)->send($to, 'LeadPilot', '[LeadPilot] SMTP test ' . now(config('leadpilot.timezone'))->format('D H:i'), "This is a LeadPilot SMTP test.\n\nIf you can read this, outbound email works. Reply to it to test reply sync (php artisan leadpilot:sync-replies).");
        $status = in_array(config('mail.default'), ['log', 'array'], true) ? 'LOGGED ONLY (MAIL_MAILER=' . config('mail.default') . ', nothing left the server)' : 'ACCEPTED by the SMTP server';
        app(\App\Services\Integrations\ProviderHealthService::class)->success('smtp', true);
        $this->info("{$status} in " . (int) ((microtime(true) - $t) * 1000) . " ms. Message-ID: {$id}");
        $this->line('Accepted is not the same as delivered: check the inbox (and Spam) of ' . $to . '.');
    } catch (\Throwable $e) {
        app(\App\Services\Integrations\ProviderHealthService::class)->failure('smtp', $e->getMessage());
        $this->error('FAILED: ' . \App\Services\Integrations\ProviderHealthService::redact(mb_substr($e->getMessage(), 0, 300)));
        $this->warn('Diagnosis: ' . app(\App\Services\Autopilot\LiveValidationRunner::class)->smtpHint($e->getMessage()));

        return 1;
    }
})->purpose('Send ONE SMTP test email to your own admin address and report the real provider result');

Artisan::command('leadpilot:overture-warm {--city=* : "City, Country" to download (default: every city an active profile searches with Overture)}', function () {
    $adapter = app(\App\Services\Discovery\DiscoveryManager::class)->getAdapter('overture_places');
    if (!$adapter || !$adapter->isConfigured()) {
        $this->warn('Overture is not configured: put the DuckDB CLI on the server and set OVERTURE_DUCKDB_BIN.');

        return 0;
    }
    $places = (array) $this->option('city');
    if (!$places) {
        foreach (\App\Models\IcpProfile::where('is_active', true)->get() as $icp) {
            $places = array_merge($places, (array) (app(\App\Services\Hunting\IcpSearchConfigBuilder::class)->build($icp)['overture_places']['places'] ?? []));
        }
    }
    foreach (array_values(array_unique($places)) as $place) {
        try {
            $w = $adapter->warm($place);
            $this->info(sprintf('%s: ready (release %s, %.1f MB, %s s)', $place, $w['release'], $w['bytes'] / 1048576, $w['seconds']));
        } catch (\Throwable $e) {
            $this->error("{$place}: " . mb_substr($e->getMessage(), 0, 300));
        }
    }

    return 0;
})->purpose('Download Overture places for the searched cities ahead of time (once per monthly release)');

tenantSchedule('leadpilot:find-websites --limit=80 --seconds=900')->dailyAt('02:30')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(30)->runInBackground();
tenantSchedule('leadpilot:english-names --limit=100 --seconds=420')->dailyAt('02:55')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(15)->runInBackground();
tenantSchedule('leadpilot:find-people --limit=150 --seconds=900')->dailyAt('03:10')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(30)->runInBackground();
// Discovery adds more shared-inbox companies a day than one nightly run can read; three short daytime runs keep the
// unaudited backlog shrinking (each audit is how an owner's name, website gaps and the first-line evidence are found).
foreach (['09:10', '15:10', '21:10'] as $at) {
    tenantSchedule('leadpilot:find-people --limit=60 --seconds=540')->dailyAt($at)->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(15)->runInBackground();
}
// one more try for messages lost to a passing mail-server or WhatsApp-gateway fault (see RetryFailedSendsCommand)
tenantSchedule('leadpilot:retry-failed')->hourlyAt(25)->withoutOverlapping(30)->runInBackground();
// every morning except Sunday: who is waiting for an answer from us, to the team on WhatsApp / e-mail
tenantSchedule('leadpilot:waiting-digest')->days([1, 2, 3, 4, 5, 6])->at('09:40')->timezone(config('leadpilot.timezone', 'Asia/Karachi'));
// every hour in office hours: a reply left 24 h without an answer is escalated once (LEADPILOT_ESCALATE_TO, else admins)
tenantSchedule('leadpilot:escalate-waiting')->days([1, 2, 3, 4, 5, 6])->hourlyAt(50)->between('9:00', '20:00')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(30);
// Calendly bookings become meetings on their leads (stage, stopped follow-ups, tasks, alerts); nothing without CALENDLY_TOKEN
// prospects who replied get an answer within minutes (only when the policy reply.auto_respond is automatic)
tenantSchedule('leadpilot:auto-reply')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
tenantSchedule('leadpilot:calendly-sync')->everyTenMinutes()->withoutOverlapping(15)->runInBackground();
tenantSchedule('leadpilot:whatsapp-outreach')->everyThirtyMinutes()->withoutOverlapping(25)->runInBackground();
tenantSchedule('leadpilot:build-reports --limit=25 --seconds=420')->dailyAt('05:40')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(15)->runInBackground();
tenantSchedule('leadpilot:build-reports --limit=15 --seconds=300')->dailyAt('12:40')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(15)->runInBackground();
tenantSchedule('leadpilot:address-inboxes')->dailyAt('04:50')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(15)->runInBackground();
tenantSchedule('leadpilot:find-emails --limit=60 --seconds=600')->dailyAt('03:40')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(20)->runInBackground();
// second pass for decision-makers that daytime audits (autopilot, website finder) put on the record
tenantSchedule('leadpilot:find-emails --limit=40 --seconds=420')->dailyAt('14:40')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(15)->runInBackground();
tenantSchedule('leadpilot:radar --days=3')->cron('17 */2 * * *')->withoutOverlapping(10)->runInBackground();
tenantSchedule('leadpilot:fresh-businesses')->dailyAt('05:10')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(30)->runInBackground();
tenantSchedule('leadpilot:weekly-review')->weeklyOn(1, '09:20')->timezone(config('leadpilot.timezone', 'Asia/Karachi'));
tenantSchedule('leadpilot:overture-warm')->dailyAt('04:20')->timezone(config('leadpilot.timezone', 'Asia/Karachi'))->withoutOverlapping(180)->runInBackground();
