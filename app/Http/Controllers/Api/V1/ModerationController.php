<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ReportReason;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\PublicUserResource;
use App\Models\Collection;
use App\Models\Report;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Reporting profiles and collections, and blocking users (Google Play's User Generated Content
 * policy). Reports wait for an admin under Moderation → Reports. A blocked user's profile,
 * collections and follower entries are hidden from the blocker, and they can't follow the
 * blocker; blocking also ends follows between the two.
 */
#[Group('Safety', 'Reporting profiles and collections, and blocking users.', weight: 23)]
class ModerationController extends Controller
{
    /**
     * Report a profile. `reason` is one of spam, harassment, hate, sexual, violence,
     * impersonation or other; `details` is required for other. Reporting the same profile again
     * while the first report is open updates it.
     */
    public function reportUser(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        abort_unless(UserProfileController::canSee($viewer, $user), 404);

        if ($user->is($viewer)) {
            throw ValidationException::withMessages(['user' => __('You cannot report yourself.')]);
        }

        return $this->report($request, $user);
    }

    /**
     * Report a collection, by its share token (the end of `share_url`) or, for a public one, its
     * id. The same reasons as for profiles.
     */
    public function reportCollection(Request $request, string $token): JsonResponse
    {
        $viewer = $request->user();
        $collection = Collection::with('user')->where('share_token', $token)->first()
            ?? (ctype_digit($token) ? Collection::with('user')->where('is_public', true)->find($token) : null);

        abort_unless($collection && $collection->user && UserProfileController::canSee($viewer, $collection->user), 404);

        if ($collection->user_id === $viewer->id) {
            throw ValidationException::withMessages(['collection' => __('You cannot report your own collection.')]);
        }

        return $this->report($request, $collection);
    }

    /**
     * Users the signed-in user blocked, newest first, so they can be unblocked in Settings.
     */
    public function blocked(Request $request): JsonResponse
    {
        $page = Pagination::paginate(
            $request->user()->blockedUsers()->with('media')
                // By alias: the cursor would otherwise read the user's own dates.
                ->select('users.*', 'blocks.created_at as blocked_at')
                ->orderByDesc('blocked_at')->orderByDesc('users.id'),
            $request,
        );

        return Pagination::response($page, PublicUserResource::class);
    }

    /**
     * Block a user. Their profile, collections and follower entries are hidden from you, they
     * can't follow you, and follows between you both end.
     */
    public function block(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        abort_unless($user->is_public || $viewer->hasBlocked($user), 404);

        if ($user->is($viewer)) {
            throw ValidationException::withMessages(['user' => __('You cannot block yourself.')]);
        }

        $viewer->block($user);

        return response()->json(['data' => ['blocked' => true]]);
    }

    public function unblock(Request $request, User $user): Response
    {
        $request->user()->unblock($user);

        return response()->noContent();
    }

    protected function report(Request $request, Model $reportable): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', Rule::enum(ReportReason::class)],
            'details' => ['nullable', 'string', 'max:1000', 'required_if:reason,'.ReportReason::Other->value],
        ]);

        $report = Report::updateOrCreate([
            'reporter_id' => $request->user()->id,
            'reportable_type' => $reportable->getMorphClass(),
            'reportable_id' => $reportable->getKey(),
            'status' => Report::PENDING,
        ], [
            'reason' => $validated['reason'],
            'details' => $validated['details'] ?? null,
        ]);

        return response()->json(['data' => [
            'id' => $report->id,
            'status' => $report->status,
            'message' => __('Thanks. Our team will review this report.'),
        ]], $report->wasRecentlyCreated ? 201 : 200);
    }
}
