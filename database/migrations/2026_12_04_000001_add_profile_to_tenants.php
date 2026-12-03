<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A business's own identity (name, sender name, website) used in its e-mails, reports and WhatsApp texts. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('tenants', 'profile')) {
            Schema::table('tenants', fn (Blueprint $t) => $t->json('profile')->nullable()->after('limits'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tenants', 'profile')) {
            Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('profile'));
        }
    }
};
