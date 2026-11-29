<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smart_feeds', function (Blueprint $table) {
            $table->timestamp('featured_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('smart_feeds', function (Blueprint $table) {
            $table->dropIndex(['featured_at']);
            $table->dropColumn('featured_at');
        });
    }
};
