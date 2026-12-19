<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The devices signed in to the account: phones running the app, and watches or the watch
 * companion. Signing one out deletes its token and its push registration.
 */
#[Group('Account', weight: 2)]
class SessionController extends Controller
{
    public function index(Request $request): array
    {
        $currentId = $request->user()->currentAccessToken()->id;

        return ['data' => $request->user()->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'app' => $token->can('mobile') && ! $token->can('watch') ? 'phone' : 'watch',
                'current' => $token->id === $currentId,
                'last_used_at' => $token->last_used_at?->utc()->toIso8601ZuluString(),
                'created_at' => $token->created_at?->utc()->toIso8601ZuluString(),
            ])
            ->all()];
    }

    public function destroy(Request $request, int $session): Response
    {
        $request->user()->tokens()->whereKey($session)->firstOrFail()->delete();

        return response()->noContent();
    }
}
