<?php

namespace App\Http\Resources\V1;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Another user, as anyone may see them: never the email or settings.
 *
 * @mixin User
 */
class PublicUserResource extends Resource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'avatar' => $this->avatarUrl(),
            // A private profile (/u/{username}) is not found for anyone else, so no link to it.
            'profile_url' => $this->username && $this->is_public ? $this->profileUrl() : null,
            // Only in lists of people: whether the signed-in user follows them.
            'following' => $this->whenHas('viewer_follows', fn ($value) => (bool) $value),
        ];
    }
}
