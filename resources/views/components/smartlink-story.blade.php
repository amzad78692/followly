@props(['post'])

{{-- SmartLink page card: the post, then every platform it was shared on with an "Open on …" link. --}}
<div {{ $attributes->class('card') }}>
    <x-post-card :post="$post" class="border-0! bg-transparent! shadow-none!" />
    <div class="flex flex-wrap items-center gap-2 border-t border-zinc-100 px-4 py-2.5 sm:px-5">
        @if ($post->versions->count() > 1)
            <span class="rounded-full bg-accent/10 px-2 py-0.5 text-xs font-semibold text-accent">SmartLink</span>
            <span class="text-xs text-zinc-500">{{ $post->versions->count() }} platforms</span>
        @endif
        <span class="flex flex-wrap gap-2 sm:ms-auto">
            @foreach ($post->versions as $version)
                <flux:button size="sm" :href="$version->permalink" target="_blank" rel="noopener">
                    <x-platform-icon :platform="$version->platform" size="size-4" class="me-1.5" /> Open on {{ $version->platform->label() }}
                </flux:button>
            @endforeach
        </span>
    </div>
</div>
