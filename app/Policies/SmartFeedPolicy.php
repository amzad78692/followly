<?php

namespace App\Policies;

use App\Models\SmartFeed;
use App\Models\User;

class SmartFeedPolicy
{
    public function update(User $user, SmartFeed $feed): bool
    {
        return $feed->user_id === $user->id;
    }

    public function delete(User $user, SmartFeed $feed): bool
    {
        return $this->update($user, $feed);
    }
}
