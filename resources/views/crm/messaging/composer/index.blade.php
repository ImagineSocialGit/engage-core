<x-messaging.composer.frame title="Saved message drafts">
    <div class="mx-auto w-full max-w-3xl flex-1 space-y-5 overflow-y-auto p-4 sm:p-8">
        @if(session('status'))
            <p role="status" class="rounded-lg bg-emerald-50 p-3 text-emerald-900">{{ session('status') }}</p>
        @endif
        @if($errors->any())
            <ul role="alert" class="list-disc rounded-lg bg-red-50 p-4 pl-8 text-red-900">
                @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-slate-600">Continue a message you haven't finished yet.</p>
            @if($contexts !== [])
                <form method="POST" action="{{ route('crm.messaging.composer.store') }}">
                    @csrf
                    <button class="rounded-lg bg-slate-950 px-4 py-2 font-semibold text-white">New message</button>
                </form>
            @endif
        </div>
        @forelse($drafts as $draft)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 p-4">
                <div class="min-w-0">
                    <a href="{{ route('crm.messaging.composer.show', ['draft' => $draft->getKey()]) }}" class="break-words font-semibold text-slate-900 underline">{{ $draft->name ?: 'Untitled message' }}</a>
                    <p class="text-sm text-slate-600">{{ $draftContextLabels[$draft->related_to] ?? 'Context not selected or unavailable' }} · {{ $draft->updated_at->diffForHumans() }}</p>
                </div>
                <a href="{{ route('crm.messaging.composer.show', ['draft' => $draft->getKey()]) }}" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold">Continue</a>
            </div>
        @empty
            <p class="rounded-xl border border-slate-200 p-6 text-slate-600">You don't have any saved drafts.</p>
        @endforelse
        {{ $drafts->links() }}
    </div>
</x-messaging.composer.frame>