<?php

namespace App\Services\Integrations;

use Illuminate\Support\Facades\Http;

/** Calendly API v2, read-only: who the token belongs to, their scheduled events and each event's invitees. */
class CalendlyClient
{
    /** A token to try before it is saved (set by withToken). */
    protected ?string $tryToken = null;

    public function withToken(string $token): static
    {
        $c = clone $this;
        $c->tryToken = $token;

        return $c;
    }

    public function isConfigured(): bool
    {
        // the first business uses the install's token; every other business only its own verified one, so nobody pulls
        // another business's bookings into its leads
        return app(\App\Services\Integrations\TenantConnections::class)->calendlyToken() !== null;
    }

    protected function get(string $urlOrPath, array $query = []): array
    {
        $url = str_starts_with($urlOrPath, 'http') ? $urlOrPath : rtrim((string) config('leadpilot.calendly.api'), '/') . $urlOrPath;
        $res = Http::withToken((string) ($this->tryToken ?? app(\App\Services\Integrations\TenantConnections::class)->calendlyToken()))->acceptJson()->timeout(15)->retry(2, 500, throw: false)->get($url, $query);
        if (!$res->successful()) {
            throw new \RuntimeException('Calendly answered HTTP ' . $res->status() . ': ' . mb_substr((string) $res->body(), 0, 200));
        }

        return (array) $res->json();
    }

    /** The Calendly user the token belongs to: ['uri' => ..., 'name' => ..., 'timezone' => ...]. */
    public function me(): array
    {
        return (array) ($this->get('/users/me')['resource'] ?? []);
    }

    /** Scheduled events of a user starting after $minStart, every page. $status: active | canceled. */
    public function events(string $userUri, \DateTimeInterface $minStart, string $status = 'active'): array
    {
        $out = [];
        $query = ['user' => $userUri, 'min_start_time' => \Carbon\Carbon::instance($minStart)->utc()->format('Y-m-d\TH:i:s\Z'), 'status' => $status, 'count' => 100, 'sort' => 'start_time:asc'];
        for ($page = 0; $page < 10; $page++) {
            $body = $this->get('/scheduled_events', $query);
            $out = array_merge($out, (array) ($body['collection'] ?? []));
            $next = $body['pagination']['next_page_token'] ?? null;
            if (!$next) {
                break;
            }
            $query['page_token'] = $next;
        }

        return $out;
    }

    public function invitees(string $eventUri): array
    {
        return (array) ($this->get(rtrim($eventUri, '/') . '/invitees', ['count' => 100])['collection'] ?? []);
    }
}
