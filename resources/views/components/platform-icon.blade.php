@props(['platform', 'size' => 'size-4'])

@php
$platform = \App\Enums\Platform::tryFrom($platform instanceof \App\Enums\Platform ? $platform->value : (string) $platform);
$bg = match ($platform?->value) {
    'youtube' => 'bg-red-600',
    'instagram' => 'bg-linear-to-tr from-amber-400 via-pink-500 to-purple-600',
    'facebook' => 'bg-[#1877F2]',
    'linkedin' => 'bg-[#0A66C2]',
    'spotify' => 'bg-[#1DB954]',
    'apple_podcasts' => 'bg-linear-to-b from-fuchsia-500 to-purple-700',
    default => 'bg-zinc-900',
};
@endphp

<span {{ $attributes->class([$size, $bg, 'inline-flex shrink-0 items-center justify-center rounded-[25%] text-white']) }} title="{{ $platform?->label() }}">
    @switch($platform?->value)
        @case('youtube')
            <svg viewBox="0 0 24 24" class="size-[55%]" fill="currentColor"><path d="M8 5.5v13l11-6.5z"/></svg>
            @break
        @case('instagram')
            <svg viewBox="0 0 24 24" class="size-[62%]" fill="none" stroke="currentColor" stroke-width="2.4"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="currentColor" stroke="none"/></svg>
            @break
        @case('tiktok')
            <svg viewBox="0 0 24 24" class="size-[62%]" fill="currentColor"><path d="M19.59 6.69a4.83 4.83 0 0 1-3.77-4.25V2h-3.45v13.67a2.89 2.89 0 0 1-5.2 1.74 2.89 2.89 0 0 1 2.31-4.64 2.93 2.93 0 0 1 .88.13V9.4a6.84 6.84 0 0 0-1-.05A6.33 6.33 0 0 0 5 20.1a6.34 6.34 0 0 0 10.86-4.43v-7a8.16 8.16 0 0 0 4.77 1.52v-3.4a4.85 4.85 0 0 1-1-.1z"/></svg>
            @break
        @case('x')
            <svg viewBox="0 0 24 24" class="size-[55%]" fill="currentColor"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z"/></svg>
            @break
        @case('facebook')
            <svg viewBox="0 0 24 24" class="size-[60%]" fill="currentColor"><path d="M13.5 21v-7.5h2.6l.4-3h-3V8.6c0-.9.3-1.5 1.5-1.5h1.6V4.4c-.3 0-1.2-.1-2.3-.1-2.3 0-3.8 1.4-3.8 3.9v2.3H8v3h2.5V21z"/></svg>
            @break
        @case('threads')
            <svg viewBox="0 0 24 24" class="size-[58%]" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M16.5 11.2c-.3-2.4-1.9-3.7-4.3-3.7-2.3 0-3.7 1.4-3.7 3.2 0 1.7 1.3 2.8 3.4 2.8 2.6 0 4.2-1.6 4.2-4.6"/><path d="M16.1 8.9c2.9 1 3.9 3.2 3.4 5.6-.7 3.4-3.6 5.5-7.5 5.5-4.6 0-7.5-3.1-7.5-8s2.9-8 7.5-8c3.1 0 5.4 1.3 6.6 3.7"/></svg>
            @break
        @case('linkedin')
            <svg viewBox="0 0 24 24" class="size-[56%]" fill="currentColor"><path d="M4 9h3.6v11H4zM5.8 3.5a2.1 2.1 0 1 1 0 4.2 2.1 2.1 0 0 1 0-4.2zM9.8 9h3.4v1.5h.1c.5-.9 1.7-1.8 3.4-1.8 3.6 0 4.3 2.4 4.3 5.4V20h-3.6v-5.3c0-1.3 0-2.9-1.8-2.9s-2.1 1.4-2.1 2.8V20H9.8z"/></svg>
            @break
        @case('spotify')
            <svg viewBox="0 0 24 24" class="size-[60%]" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M5 8.5c4.6-1.4 9.6-1 14 1.3M6 12.3c3.8-1.1 7.9-.7 11.4 1.1M7 15.9c3-.8 6.1-.5 8.8.9"/></svg>
            @break
        @case('apple_podcasts')
            <svg viewBox="0 0 24 24" class="size-[60%]" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M7.5 17a7 7 0 1 1 9 0"/><path d="M9.6 14.4a3.4 3.4 0 1 1 4.8 0"/><circle cx="12" cy="11.2" r="1.1" fill="currentColor" stroke="none"/><path d="M12 14.5v5.5"/></svg>
            @break
    @endswitch
</span>
