<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Tenancy\StarterKit;
use Illuminate\Console\Command;

/** Gives an existing business the starter templates and target profiles (nothing that exists is changed). */
class StarterKitCommand extends Command
{
    protected $signature = 'leadpilot:starter-kit {tenant : Business id}';

    protected $description = 'Add the starter e-mail templates and (switched off) target profiles to a business';

    public function handle(StarterKit $kit): int
    {
        $tenant = Tenant::find((int) $this->argument('tenant'));
        if (!$tenant) {
            $this->error('No business with that id.');

            return self::FAILURE;
        }
        $added = $kit->apply($tenant->id);
        $this->info("{$tenant->name}: {$added['templates']} template(s) and {$added['profiles']} target profile(s) added.");

        return self::SUCCESS;
    }
}
