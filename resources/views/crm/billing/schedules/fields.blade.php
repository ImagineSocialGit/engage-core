<x-ui.card>
    <div class="space-y-4">
        <h2 class="text-lg font-semibold">Billing arrangement</h2>
        @if($schedule && $schedule->generated_count > 0)
            <p>Arrangement: <strong>{{ $schedule->kind === 'installments' ? 'Installments' : 'Recurring invoices' }}</strong></p>
            <input type="hidden" name="arrangement" value="{{ $schedule->kind }}">
        @else
        <label class="block">Arrangement
            <select name="arrangement" x-model="arrangement" @change="if (arrangement === 'installments') recurrenceMode = 'interval'" class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                @unless($schedule)<option value="single">Single invoice</option>@endunless
                <option value="installments">Split into installments</option>
                <option value="recurring">Recurring invoices</option>
            </select>
        </label>
        @endif
        <div x-show="arrangement !== 'single'" x-cloak class="space-y-4">
            @unless($schedule)<input type="hidden" name="schedule_token" value="{{ $oldText('schedule_token', (string) \Illuminate\Support\Str::uuid()) }}" :disabled="arrangement === 'single'">@endunless
            <label class="block">Schedule name<x-ui.form.input class="mt-1 border-slate-300" name="schedule_label" :value="$oldText('schedule_label')" maxlength="150" x-bind:disabled="arrangement === 'single'" x-bind:required="arrangement !== 'single'" placeholder="Quarterly hosting" /></label>
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block">{{ $schedule && $schedule->generated_count > 0 ? 'Next occurrence on or after' : 'Start on or after' }}<x-ui.form.input class="mt-1 border-slate-300" type="date" name="starts_on" :value="$oldText('starts_on', \App\Modules\Billing\Models\BillingInvoice::today())" x-bind:disabled="arrangement === 'single'" x-bind:required="arrangement !== 'single'" /></label>
                <label x-show="arrangement === 'recurring'" class="block">End date (optional)<x-ui.form.input class="mt-1 border-slate-300" type="date" name="ends_on" :value="$oldText('ends_on')" x-bind:disabled="arrangement !== 'recurring'" /></label>
                @if($schedule?->financialTermsLocked())
                    <p>Number of installments: <strong>{{ $schedule->installment_count }}</strong></p>
                    <input type="hidden" name="installment_count" value="{{ $schedule->installment_count }}">
                @else
                <label x-show="arrangement === 'installments'" class="block">Number of installments<x-ui.form.input class="mt-1 border-slate-300" type="number" name="installment_count" :value="$oldText('installment_count', '4')" min="2" max="120" x-bind:disabled="arrangement !== 'installments'" x-bind:required="arrangement === 'installments'" /></label>
                @endif
            </div>
            <label class="block" x-show="arrangement === 'recurring'">Schedule by
                <select name="recurrence_mode" x-model="recurrenceMode" :disabled="arrangement === 'single'" class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                    <option value="interval">Calendar interval</option>
                    <option value="annual_dates">Specific annual dates</option>
                </select>
            </label>
            <div x-show="recurrenceMode === 'interval'" class="grid gap-4 sm:grid-cols-2">
                <label class="block">Repeat every<x-ui.form.input class="mt-1 border-slate-300" type="number" name="interval" :value="$oldText('interval', '1')" min="1" max="120" x-bind:disabled="arrangement === 'single' || recurrenceMode !== 'interval'" x-bind:required="arrangement !== 'single' && recurrenceMode === 'interval'" /></label>
                <label class="block">Interval unit
                    <select name="interval_unit" :disabled="arrangement === 'single' || recurrenceMode !== 'interval'" class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                        @foreach(['days' => 'Days', 'weeks' => 'Weeks', 'months' => 'Months'] as $unit => $label)
                            <option value="{{ $unit }}" @selected($oldText('interval_unit', 'months') === $unit)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <p class="text-sm text-slate-600 sm:col-span-2">Use 3 months for quarterly or 12 months for annually. Short months use their last day without changing the original anchor.</p>
            </div>
            <label x-show="recurrenceMode === 'annual_dates'" class="block">Annual dates (MM-DD, separated by commas)
                <x-ui.form.input class="mt-1 border-slate-300" name="annual_dates" :value="$oldText('annual_dates')" maxlength="200" placeholder="03-15, 06-15, 09-15, 12-15" x-bind:disabled="arrangement === 'single' || recurrenceMode !== 'annual_dates'" x-bind:required="arrangement !== 'single' && recurrenceMode === 'annual_dates'" />
                <span class="text-sm text-slate-600">February 29 is skipped in non-leap years.</span>
            </label>
            <p class="text-sm text-slate-600">Dates use {{ $schedule?->timezone ?? config('client.timezone', 'UTC') }}. @if($schedule) Changing the next date or frequency replaces the remaining schedule, including any missed occurrences. Leaving timing unchanged preserves the original calendar anchor. @else Preview before activating; activation issues invoices automatically on scheduled dates, but does not send or charge them. @endif</p>
        </div>
    </div>
</x-ui.card>