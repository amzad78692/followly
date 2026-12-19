<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\NotificationResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * In-app notifications: the bell. The same filters as pages/notifications on the website.
 */
#[Group('Notifications', weight: 10)]
class NotificationController extends Controller
{
    /** pages/notifications filters. */
    public const FILTERS = ['all', 'unread', 'posts', 'alerts', 'system', 'creators', 'keywords', 'topics', 'breaking'];

    /** Filter => notification types it shows. */
    protected const TYPES = ['posts' => ['new-post'], 'alerts' => ['keyword-alert']];

    /** Radar filters => alert kind. */
    protected const KINDS = ['creators' => 'creator', 'keywords' => 'keyword', 'topics' => 'topic', 'breaking' => 'breaking'];

    /**
     * Notifications, newest first. `meta.unread_count` is the bell's number.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['filter' => ['nullable', Rule::in(NotificationController::FILTERS)]]);
        $filter = $validated['filter'] ?? 'all';
        $user = $request->user();
        $kind = self::KINDS[$filter] ?? null;

        $page = Pagination::paginate(
            ($filter === 'unread' ? $user->unreadNotifications() : $user->notifications())->getQuery()->reorder()
                ->when(self::TYPES[$filter] ?? null, fn (Builder $q, $types) => $q->whereIn('type', $types))
                ->when($filter === 'system', fn (Builder $q) => $q->whereNotIn('type', array_merge(...array_values(self::TYPES))))
                ->when($kind, fn (Builder $q) => $q->where('type', 'keyword-alert')->where(fn ($q) => match ($kind) {
                    'breaking' => $q->where('data->breaking', true),
                    // Alerts from before Radar have no kinds and are keyword alerts.
                    'keyword' => $q->whereJsonContains('data->kinds', $kind)->orWhereNull('data->kinds'),
                    default => $q->whereJsonContains('data->kinds', $kind),
                }))
                ->orderByDesc('created_at')->orderByDesc('id'),
            $request,
        );

        return Pagination::response($page, NotificationResource::class, ['unread_count' => $user->unreadNotifications()->count()]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['unread_count' => $request->user()->unreadNotifications()->count()]]);
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $request->user()->notifications()->findOrFail($notification)->markAsRead();

        return $this->unreadCount($request);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return $this->unreadCount($request);
    }
}
