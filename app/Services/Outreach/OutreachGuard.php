<?php

namespace App\Services\Outreach;

use App\Models\OutreachSetting;
use App\Services\Autopilot\AutonomyPolicyService;
use App\Services\Autopilot\WorkflowControlService;

/**
 * Hard stops that apply to EVERY email to a prospect — automated or human-approved:
 * emergency stop, dry-run mode, controlled-pilot recipient, paused workflow, prohibited action.
 * (Sending window and caps apply to scheduled sends; human-approved sends outside the window are deferred.)
 */
class OutreachGuard
{
    /** @return string|null reason the send must not happen now */
    public static function blockReason(string $workflow, ?string $action = null, ?string $recipient = null): ?string
    {
        $s = OutreachSetting::current();
        if ($s->isEmergencyStopped()) {
            return 'Global emergency stop is active.';
        }
        if (!app(\App\Services\Mail\TenantMailbox::class)->isReady()) {
            // The first business has the install's .env mailbox. Every other business must connect its own and pass the
            // test (Settings → Mailbox): nothing is ever sent in another business's name.
            return 'This business has not connected a tested mailbox yet (Settings → Mailbox), so nothing is e-mailed in its name.';
        }
        if ($missing = \App\Support\Agency::missing()) {
            return 'Fill in Settings → Business profile (' . implode(', ', $missing) . '): it signs every e-mail, so nothing is sent without it.';
        }
        if ($s->isDryRun()) {
            return 'System is in DRY-RUN mode: no email is sent to prospects (switch mode in Settings → Outreach Engine).';
        }
        if ($s->isControlledPilot() && $recipient) {
            $pilot = strtolower(trim((string) $s->controlled_pilot_recipient));
            if ($pilot !== '' && strtolower(trim($recipient)) !== $pilot) {
                return "Controlled-pilot mode: only {$pilot} may receive email.";
            }
        }
        if ($s->isLive() && $recipient && OutreachSetting::publicUrlIsLocal()
            && strtolower(trim($recipient)) !== strtolower(trim((string) $s->controlled_pilot_recipient))) {
            return 'APP_URL is a local address: unsubscribe links would not open for the prospect. Set a public APP_URL before live sending.';
        }
        if (app(WorkflowControlService::class)->isPaused($workflow)) {
            return ucfirst(str_replace('_', ' ', $workflow)) . ' workflow is paused.';
        }
        if ($action && app(AutonomyPolicyService::class)->isProhibited($action)) {
            return "Action {$action} is prohibited by the Autonomy policy.";
        }

        return null;
    }
}
