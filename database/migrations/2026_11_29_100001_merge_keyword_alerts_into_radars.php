<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Radar watches creators, keywords and topics. Keyword alerts become keyword radars
 * (same ids, so old links keep working) and their table goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('radars', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('target');
            $table->json('platforms')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->index(['type', 'enabled']);
            $table->index(['type', 'target']);
        });

        DB::table('radars')->insertUsing(
            ['id', 'user_id', 'type', 'target', 'enabled', 'created_at', 'updated_at'],
            DB::table('keyword_alerts')->select('id', 'user_id', DB::raw("'keyword'"), 'keyword', 'enabled', 'created_at', 'updated_at')
        );

        Schema::drop('keyword_alerts');
    }

    public function down(): void
    {
        Schema::create('keyword_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('keyword');
            $table->timestamps();
            $table->boolean('enabled')->default(true);
        });

        DB::table('keyword_alerts')->insertUsing(
            ['id', 'user_id', 'keyword', 'enabled', 'created_at', 'updated_at'],
            DB::table('radars')->where('type', 'keyword')->select('id', 'user_id', 'target', 'enabled', 'created_at', 'updated_at')
        );

        Schema::drop('radars');
    }
};
