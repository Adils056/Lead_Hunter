<?php

namespace App\Services\Tenancy;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes a business and everything that belongs to it: its leads, companies, e-mails, replies, settings and users.
 * Nothing of any other business is touched. This cannot be undone; the caller (TenantController) only allows it for a
 * suspended business, after its name was typed, and never for the first business.
 */
class TenantPurger
{
    /** @return array<string,int> rows deleted per table (only tables that had rows) */
    public function purge(Tenant $tenant, int $defaultTenantId): array
    {
        if ($tenant->id === $defaultTenantId) {
            throw new \LogicException('The first business cannot be removed.');
        }

        $deleted = [];
        // children are deleted together with their parents, so foreign keys are off for the duration; the switch is
        // per connection and cannot be changed inside a transaction, hence outside it
        Schema::disableForeignKeyConstraints();
        try {
            DB::transaction(function () use ($tenant, &$deleted) {
                $userIds = DB::table('users')->where('tenant_id', $tenant->id)->pluck('id')->all();
                $emails = DB::table('users')->where('tenant_id', $tenant->id)->pluck('email')->all();

                // rows tied to the business's users that carry no tenant_id of their own
                foreach ([['role_user', 'user_id'], ['sessions', 'user_id']] as [$table, $col]) {
                    if ($userIds && Schema::hasTable($table)) {
                        $deleted[$table] = DB::table($table)->whereIn($col, $userIds)->delete();
                    }
                }
                if ($userIds && Schema::hasTable('notifications')) {
                    $deleted['notifications'] = DB::table('notifications')->where('notifiable_type', 'like', '%User')->whereIn('notifiable_id', $userIds)->delete();
                }
                if ($emails && Schema::hasTable('password_reset_tokens')) {
                    DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
                }

                foreach (array_diff(Tenant::OWNED_TABLES, ['users']) as $table) {
                    if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
                        $n = DB::table($table)->where('tenant_id', $tenant->id)->delete();
                        $n && $deleted[$table] = $n;
                    }
                }
                $deleted['users'] = DB::table('users')->where('tenant_id', $tenant->id)->delete();
                $tenant->delete();
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        return array_filter($deleted);
    }
}
