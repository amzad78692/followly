<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('influencer_accounts', function (Blueprint $table) {
            // Scheduled YouTube premieres and live streams from the last sync: [{external_id, title, permalink, starts_at}].
            $table->json('upcoming')->nullable()->after('last_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('influencer_accounts', function (Blueprint $table) {
            $table->dropColumn('upcoming');
        });
    }
};
