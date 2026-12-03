<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a business that does not sell websites sells: its own offers, written by its admin. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('offers')) {
            return;
        }
        Schema::create('offers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable()->index();
            $t->string('slug', 80);
            $t->string('label', 80);
            $t->string('pitch', 220);                 // finishes: "We help businesses like yours with ..."
            $t->json('industries')->nullable();       // keywords of the businesses it fits; empty = any
            $t->json('triggers')->nullable();         // extra buying signals that also make it relevant
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['tenant_id', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offers');
    }
};
