<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\UserResource;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The signed-in user, with the counts the app shows in its menus and a summary of their
 * notification settings. Phase 4 adds profile editing, settings and account deletion.
 */
class MeController extends Controller
{
    public function show(Request $request): UserResource
    {
        $user = $request->user();

        return (new UserResource($user))->additional(['meta' => [
            'counts' => $this->counts($user),
            'settings' => [
                'notify_in_app' => $user->notify_in_app,
                'notify_push' => $user->notify_push,
                'push_daily_summary' => $user->push_daily_summary,
                'email_digest' => $user->email_digest?->value,
                'alerts_enabled' => $user->alerts_enabled,
                'muted_platforms' => $user->muted_platforms?->map->value->values()->all() ?? [],
            ],
        ]]);
    }

    protected function counts(User $user): array
    {
        return [
            // Creators can be soft deleted; their follows stay until the hourly clean-up.
            'following' => $user->follows()->whereHas('influencer')->count(),
            'collections' => $user->collections()->count(),
            'saved_posts' => $user->savedPosts()->count(),
            'watchlist' => $user->watchlist()->count(),
            'unread_notifications' => $user->unreadNotifications()->count(),
        ];
    }
}
