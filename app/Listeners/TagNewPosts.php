<?php

namespace App\Listeners;

use App\AI\OpenAI;
use App\Events\PostsSynced;
use App\Jobs\TagPost;

/**
 * Queue AI topics, hashtags and a summary for newly synced posts that have text, in batches.
 */
class TagNewPosts
{
    public function __construct(protected OpenAI $ai) {}

    public function handle(PostsSynced $event): void
    {
        if (! $this->ai->available()) {
            return;
        }

        $event->posts
            ->filter(fn ($post) => TagPost::text($post) !== '')
            ->pluck('id')
            ->chunk(TagPost::BATCH)
            ->each(fn ($ids) => TagPost::dispatch($ids->values()->all()));
    }
}
