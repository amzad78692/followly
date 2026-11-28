<!DOCTYPE html>
<html lang="{{ $lang ?? app()->getLocale() }}" dir="{{ $direction ?? 'ltr' }}">
<head>
    @include('partials.head')
</head>
<body class="min-h-screen bg-zinc-50 font-sans text-zinc-900 antialiased">
    <div class="flex min-h-screen flex-col items-center justify-center px-4 py-12">
        <x-brand class="mb-8" />

        <div class="card w-full max-w-sm rounded-3xl! p-8">
            {{ $slot }}
        </div>
    </div>

    @fluxScripts
</body>
</html>
