<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Instagram no longer falls back to Apify, so nothing reads "via" any more.
    public function up(): void
    {
        Schema::table('influencer_accounts', function (Blueprint $table) {
            $table->dropColumn('via');
        });
    }

    public function down(): void
    {
        Schema::table('influencer_accounts', function (Blueprint $table) {
            $table->string('via', 20)->nullable()->after('platform');
        });
    }
};
