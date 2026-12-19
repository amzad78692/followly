<?php

namespace App\Http\Resources\V1;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The signed-in user, with their own private fields. Only ever returned to that user.
 *
 * @mixin User
 */
class UserResource extends Resource
{
    public function toArray(Request $request): array
    {
        return [
            ...(new PublicUserResource($this->resource))->toArray($request),
            'email' => $this->email,
            'email_verified' => $this->email_verified_at !== null,
            'has_password' => $this->password !== null,
            'bio' => $this->bio,
            'location' => $this->location,
            'banner' => $this->bannerUrl(),
            'public' => (bool) $this->is_public,
            'created_at' => static::date($this->created_at),
        ];
    }
}
