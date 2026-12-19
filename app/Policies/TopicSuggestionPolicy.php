<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\TopicSuggestion;
use Illuminate\Auth\Access\HandlesAuthorization;

class TopicSuggestionPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:TopicSuggestion');
    }

    public function view(AuthUser $authUser, TopicSuggestion $topicSuggestion): bool
    {
        return $authUser->can('View:TopicSuggestion');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:TopicSuggestion');
    }

    public function update(AuthUser $authUser, TopicSuggestion $topicSuggestion): bool
    {
        return $authUser->can('Update:TopicSuggestion');
    }

    public function delete(AuthUser $authUser, TopicSuggestion $topicSuggestion): bool
    {
        return $authUser->can('Delete:TopicSuggestion');
    }

    public function restore(AuthUser $authUser, TopicSuggestion $topicSuggestion): bool
    {
        return $authUser->can('Restore:TopicSuggestion');
    }

    public function forceDelete(AuthUser $authUser, TopicSuggestion $topicSuggestion): bool
    {
        return $authUser->can('ForceDelete:TopicSuggestion');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:TopicSuggestion');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:TopicSuggestion');
    }

    public function replicate(AuthUser $authUser, TopicSuggestion $topicSuggestion): bool
    {
        return $authUser->can('Replicate:TopicSuggestion');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:TopicSuggestion');
    }

}