<?php

return [
    /*
    | Every business that uses LeadPilot is a tenant: its leads, companies, campaigns, replies, settings and users
    | carry its tenant_id and are invisible to every other tenant. Eziline, the first user of the system, is tenant 1.
    |
    | default_id: the tenant that console commands, queued jobs and visitors who are not logged in (public report
    | links, unsubscribe, webhooks) work for when nothing else says which one. A command run for another tenant takes
    | --tenant=ID (the scheduler does this for every active tenant).
    */
    'default_id' => (int) env('TENANT_DEFAULT_ID', 1),
];
