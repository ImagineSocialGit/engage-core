@props(['context'])

@if(module_enabled('messaging') && \Illuminate\Support\Facades\Route::has('crm.messaging.composer.store'))
    @if(array_key_exists($context, app(\App\Modules\Messaging\Services\MessageComposerFlow::class)->contexts()))
        <form method="POST" action="{{ route('crm.messaging.composer.store') }}" class="inline-flex">
            @csrf
            <input type="hidden" name="related_to" value="{{ $context }}">
            <button type="submit" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-900 hover:bg-slate-50">Create a message</button>
        </form>
    @endif
@endif
