<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** The only way to create or remove a super admin: from the server, never from a web page. */
class MakeSuperAdminCommand extends Command
{
    protected $signature = 'leadpilot:super-admin {email : The login e-mail} {--remove : Take the super admin right away instead}';

    protected $description = 'Give (or take away) the super admin right of an existing user';

    public function handle(): int
    {
        $user = User::withoutGlobalScope('tenant')->where('email', strtolower(trim((string) $this->argument('email'))))->first();
        if (!$user) {
            $this->error('No user with that e-mail.');

            return self::FAILURE;
        }
        if ($this->option('remove')) {
            if (User::withoutGlobalScope('tenant')->where('is_super_admin', true)->whereKeyNot($user->id)->doesntExist()) {
                $this->error('This is the only super admin: make another one first.');

                return self::FAILURE;
            }
            $user->forceFill(['is_super_admin' => false])->save();
            $this->info("{$user->email} is no longer a super admin.");

            return self::SUCCESS;
        }
        $user->forceFill(['is_super_admin' => true, 'role' => 'admin', 'is_active' => true])->save();
        $this->info("{$user->email} is now a super admin.");

        return self::SUCCESS;
    }
}
