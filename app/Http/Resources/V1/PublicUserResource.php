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
            'profile_url' => $this->username ? $this->profileUrl() : null,
        ];
    }
}
