<?php

namespace App\Http\Api;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Cursor pages for /api/v1 lists. Every list answers with the same shape:
 *
 *     {"data": [...], "meta": {"next_cursor": "eyJ…" | null, "has_more": true, "per_page": 20}}
 *
 * The app sends `cursor` (from meta.next_cursor) and optionally `per_page`. Cursors keep a feed
 * stable while new posts arrive, which page numbers do not.
 */
class Pagination
{
    /**
     * The page size the app asked for, kept between 1 and the configured maximum.
     */
    public static function perPage(Request $request, ?int $default = null): int
    {
        $default ??= config('mobile.per_page.default');

        return max(1, min($request->integer('per_page', $default), config('mobile.per_page.max')));
    }

    /**
     * Run the query as a cursor page. The query must have a full, unique ordering (end with the id).
     */
    public static function paginate(Builder|Relation $query, Request $request, ?int $default = null): CursorPaginator
    {
        return $query->cursorPaginate(static::perPage($request, $default), cursorName: 'cursor');
    }

    /**
     * Page through a ranked query (Smart feed, For You) by its computed score. The ranked query
     * becomes a subquery, so the score is a real column the cursor can continue from; page
     * numbers would repeat or skip posts as new ones arrive.
     */
    public static function paginateRanked(Builder $ranked, Request $request, string $scoreColumn = 'score'): CursorPaginator
    {
        $model = $ranked->getModel();

        return static::paginate(
            $model->newQuery()->fromSub($ranked->reorder(), $model->getTable())->orderByDesc($scoreColumn)->orderByDesc($model->getKeyName()),
            $request,
        );
    }

    /**
     * @param  class-string<JsonResource>  $resource
     */
    public static function response(CursorPaginator $page, string $resource, array $meta = []): JsonResponse
    {
        return new JsonResponse([
            'data' => $resource::collection($page->getCollection())->resolve(request()),
            'meta' => [
                'next_cursor' => $page->nextCursor()?->encode(),
                'has_more' => $page->hasMorePages(),
                'per_page' => $page->perPage(),
                ...$meta,
            ],
        ]);
    }
}
