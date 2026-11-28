<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('influencer_accounts', function (Blueprint $table) {
            // "apify" when an account the official API cannot read (a personal Instagram account) syncs through Apify instead.
            $table->string('via', 20)->nullable()->after('platform');
        });
    }

    public function down(): void
    {
        Schema::table('influencer_accounts', function (Blueprint $table) {
            $table->dropColumn('via');
        });
    }
};
