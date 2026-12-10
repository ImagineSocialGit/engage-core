@props(['title' => 'Create a message'])

<x-layouts.app :title="$title" robots="noindex, nofollow">
    <div class="flex h-dvh items-center justify-center bg-slate-700 p-0 sm:p-4 lg:p-8">
        <main class="flex h-full min-h-0 w-full flex-col overflow-hidden bg-white sm:rounded-2xl lg:max-w-6xl" aria-labelledby="composer-title">
            <header class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-4 py-4 sm:px-8">
                <h1 id="composer-title" class="text-xl font-bold text-slate-950">{{ $title }}</h1>
                <a href="{{ route('crm.messaging.message-templates.index') }}" class="text-sm font-semibold text-slate-600 underline">Return to messages</a>
            </header>
            <div class="flex min-h-0 flex-1 flex-col overflow-hidden">
                {{ $slot }}
            </div>
        </main>
    </div>
</x-layouts.app>