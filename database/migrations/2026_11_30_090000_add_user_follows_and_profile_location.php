<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9: users follow users, a free-text profile location, and a username for every
 * existing user (new users get one in User::booted()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_follows', function (Blueprint $table) {
            $table->foreignId('follower_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('followed_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['follower_id', 'followed_id']);
            $table->index('followed_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('location', 100)->nullable();
        });

        DB::table('users')->whereNull('username')->orderBy('id')->select(['id', 'name', 'email'])->each(function ($user) {
            DB::table('users')->where('id', $user->id)->update(['username' => User::uniqueUsername($user->name, $user->email)]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_follows');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('location');
        });
    }
};
