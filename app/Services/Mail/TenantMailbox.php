<?php

namespace App\Services\Mail;

use App\Models\Integration;
use App\Services\Audit\SafeFetcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Mail;

/**
 * The mailbox the current business sends from and reads replies in.
 * - The first business (Eziline) uses the install's own mailbox from .env, exactly as before.
 * - Every other business connects its own SMTP + IMAP mailbox (Gmail App Password, cPanel, Outlook ...). Its settings
 *   live in an `integrations` row (provider "mailbox"): hosts, ports and addresses as settings, passwords encrypted.
 *   Nothing is sent in a business's name until the mailbox was tested successfully (status "verified").
 */
class TenantMailbox
{
    public const PROVIDER = 'mailbox';
    public const SMTP_PORTS = [25, 465, 587, 2525];
    public const IMAP_PORTS = [993]; // IMAP is read over TLS only (see SocketImapTransport)

    public function __construct(protected TenantContext $tenants)
    {
    }

    /** The install's own .env mailbox (the first business). */
    public function usesInstallMailbox(): bool
    {
        return $this->tenants->isDefault();
    }

    public function integration(): ?Integration
    {
        return $this->usesInstallMailbox() ? null : Integration::where('provider', self::PROVIDER)->first();
    }

    /** Settings and decrypted passwords of this business's own mailbox, or null (also for the first business). */
    public function settings(): ?array
    {
        $i = $this->integration();
        if (!$i || !$i->is_active) {
            return null;
        }

        return array_merge($i->settings ?? [], $i->getDecryptedCredentials());
    }

    /** May this business send and read e-mail now? The first business always (its mailbox is in .env). */
    public function isReady(): bool
    {
        if ($this->usesInstallMailbox()) {
            return true;
        }
        $i = $this->integration();

        return $i && $i->is_active && $i->status === 'verified' && $this->settings() !== null;
    }

    public function fromAddress(): string
    {
        return $this->usesInstallMailbox() ? (string) config('mail.from.address') : (string) ($this->settings()['from_email'] ?? '');
    }

    public function fromName(): string
    {
        if ($this->usesInstallMailbox()) {
            return (string) (config('leadpilot.agency.sender_name') ?: config('mail.from.name'));
        }

        return (string) ($this->settings()['from_name'] ?? '');
    }

    /** The Laravel mailer to send with: the default one, or one built from this business's SMTP settings. */
    public function mailer(): string
    {
        if ($this->usesInstallMailbox()) {
            return (string) config('mail.default');
        }
        $s = $this->settings() ?? [];
        $name = 'tenant_' . $this->tenants->id();
        config(["mail.mailers.{$name}" => $this->smtpConfig($s)]);
        Mail::purge($name); // a changed password must not keep using the old connection

        return $name;
    }

    /** Name of the Laravel mailer for settings that are not saved yet (the "test" button). */
    public function mailerFor(array $s, string $name = 'tenant_test'): string
    {
        config(["mail.mailers.{$name}" => $this->smtpConfig($s)]);
        Mail::purge($name);

        return $name;
    }

    /** IMAP settings in the shape ReplySyncService reads, or null when nothing is connected. */
    public function imap(): ?array
    {
        if ($this->usesInstallMailbox()) {
            return (array) config('leadpilot.imap');
        }
        $s = $this->settings();
        if (!$s || empty($s['imap_host'])) {
            return null;
        }

        return ['enabled' => $this->isReady(), 'host' => $s['imap_host'], 'port' => (int) ($s['imap_port'] ?? 993),
            'username' => $s['imap_username'] ?? ($s['smtp_username'] ?? ''), 'password' => $s['imap_password'] ?? '', 'mailbox' => 'INBOX'];
    }

    protected function smtpConfig(array $s): array
    {
        $port = (int) ($s['smtp_port'] ?? 587);

        return ['transport' => 'smtp', 'scheme' => $port === 465 ? 'smtps' : 'smtp', 'host' => $s['smtp_host'] ?? '', 'port' => $port,
            'username' => $s['smtp_username'] ?? null, 'password' => $s['smtp_password'] ?? null, 'timeout' => 20,
            'local_domain' => parse_url((string) config('app.url'), PHP_URL_HOST)];
    }

    /**
     * A business types the host and port, and the server connects to them: only public mail servers on mail ports.
     * Without this a business could point the server at its own internal services (127.0.0.1, 10.x, cloud metadata).
     */
    public static function hostProblem(string $host, int $port, array $allowedPorts): ?string
    {
        $host = strtolower(trim($host));
        if ($host === '' || !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host) || !str_contains($host, '.')) {
            return 'That does not look like a mail server name (for example smtp.gmail.com).';
        }
        if (!in_array($port, $allowedPorts, true)) {
            return 'Port ' . $port . ' is not allowed here. Use ' . implode(', ', $allowedPorts) . '.';
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (array) @gethostbynamel($host);
        if (!$ips) {
            return "{$host} could not be found. Check the spelling.";
        }
        foreach ($ips as $ip) {
            if (!SafeFetcher::isPublicIp($ip)) {
                return "{$host} points to a private address, which is not allowed.";
            }
        }

        return null;
    }

    /**
     * Logs in to SMTP and IMAP with the given settings. Sends nothing, reads nothing.
     *
     * @return array{smtp: ?string, imap: ?string} an error text per part, null when it worked
     */
    public function test(array $s, ?ImapTransport $imapTransport = null): array
    {
        $out = ['smtp' => null, 'imap' => null];
        try {
            $this->mailerForTransport($s)->start();
        } catch (\Throwable $e) {
            $out['smtp'] = $this->friendly($e->getMessage());
        }
        try {
            $client = new ImapClient($imapTransport ?? new SocketImapTransport());
            $client->connect((string) $s['imap_host'], (int) ($s['imap_port'] ?? 993), 15);
            $client->login((string) ($s['imap_username'] ?? $s['smtp_username'] ?? ''), (string) ($s['imap_password'] ?? ''));
            $client->select('INBOX');
            $client->logout();
        } catch (\Throwable $e) {
            $out['imap'] = $this->friendly($e->getMessage());
        }

        return $out;
    }

    protected function mailerForTransport(array $s)
    {
        return Mail::mailer($this->mailerFor($s))->getSymfonyTransport();
    }

    /** A password mistake or a blocked port in words, not a stack trace; never echoes a password. */
    protected function friendly(string $message): string
    {
        $m = strtolower($message);

        return match (true) {
            str_contains($m, '535') || str_contains($m, 'authentication') || str_contains($m, 'authenticationfailed') || str_contains($m, 'username and password not accepted')
                => 'The server refused the username or password. For Gmail use an App Password, not the normal password.',
            str_contains($m, 'timed out') || str_contains($m, 'connection refused') || str_contains($m, 'could not connect') || str_contains($m, 'unable to connect')
                => 'Could not reach the server. Check the host and port, and that the host allows outside connections.',
            str_contains($m, 'certificate') || str_contains($m, 'ssl') || str_contains($m, 'tls') => 'The secure connection failed (certificate or port mismatch).',
            default => mb_substr(preg_replace('/\s+/', ' ', $message), 0, 160),
        };
    }
}
