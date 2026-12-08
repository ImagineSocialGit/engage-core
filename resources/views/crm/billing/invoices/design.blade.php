<x-layouts.crm title="Billing" heading="Invoice design" module="billing">
    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('crm.billing.invoices.settings.edit') }}" class="text-sm font-semibold underline">Billing settings</a>
            <a href="{{ route('crm.billing.invoices.design.preview', ['download' => 1]) }}" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold">Download saved design sample</a>
        </div>
        @if(session('status'))<p role="status" class="rounded-lg bg-green-50 p-3 text-green-800">{{ session('status') }}</p>@endif
        @if($errors->any())<div role="alert" class="rounded-lg bg-red-50 p-4 text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <p class="text-sm text-slate-600">Design changes apply to new drafts and arrangements. Existing invoice and arrangement snapshots are unchanged. The sample uses your saved business identity and payment instructions, with fictional customer and service details.</p>
        @php
            $oldText = static function (string $key, string $fallback = ''): string {
                $value = old($key, $fallback);
                return is_string($value) ? $value : $fallback;
            };
            $choices = [
                'layout' => ['Layout', \App\Modules\Billing\Services\BillingInvoiceDesign::LAYOUTS],
                'font' => ['Typography', \App\Modules\Billing\Services\BillingInvoiceDesign::FONTS],
                'density' => ['Spacing', \App\Modules\Billing\Services\BillingInvoiceDesign::DENSITIES],
                'line_style' => ['Line-item style', \App\Modules\Billing\Services\BillingInvoiceDesign::LINE_STYLES],
            ];
            $color = $oldText('color', $settings->branding['color'] ?? \App\Modules\Billing\Models\BillingInvoiceSettings::DEFAULT_COLOR);
        @endphp
        <div class="grid min-w-0 gap-5 xl:grid-cols-[minmax(300px,1fr)_minmax(0,2fr)]">
            <form method="POST" action="{{ route('crm.billing.invoices.design.update') }}" enctype="multipart/form-data" class="min-w-0 space-y-4">
                @csrf
                <x-ui.card>
                    <h2 class="mb-3 text-lg font-semibold">Appearance</h2>
                    <div class="space-y-3">
                        @foreach($choices as $key => [$label, $options])
                            <label class="block">{{ $label }}
                                <select name="design[{{ $key }}]" class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2" required>
                                    @foreach($options as $value => $optionLabel)
                                        <option value="{{ $value }}" @selected($oldText('design.'.$key, $design[$key]) === $value)>{{ $optionLabel }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endforeach
                        <label class="block">Accent color<input type="color" name="color" class="mt-1 block h-10 w-20 rounded border border-slate-300 bg-white p-1" value="{{ $color }}" required></label>
                        @if(!empty($settings->branding['logo']))
                            <img src="{{ $settings->branding['logo'] }}" alt="Current invoice logo" class="max-h-20 max-w-48 object-contain">
                            <label class="flex items-center gap-2"><input type="checkbox" name="remove_logo" value="1" @checked(old('remove_logo'))>Remove current logo</label>
                        @endif
                        <label class="block">Upload logo<input type="file" name="logo" accept="image/png,image/jpeg" class="mt-1 block w-full rounded-xl border border-slate-300 p-2"></label>
                        <p class="text-xs text-slate-600">PNG or JPEG, up to 256 KB and 1200 × 600 pixels. An uploaded logo replaces the current one.</p>
                    </div>
                </x-ui.card>
                <x-ui.card>
                    <h2 class="mb-3 text-lg font-semibold">Document content</h2>
                    <div class="space-y-3">
                        <label class="block">Header text<x-ui.form.textarea name="design[header_text]" class="mt-1" rows="2" maxlength="500">{{ $oldText('design.header_text', $design['header_text']) }}</x-ui.form.textarea></label>
                        <label class="block">Footer text<x-ui.form.textarea name="design[footer_text]" class="mt-1" rows="3" maxlength="500">{{ $oldText('design.footer_text', $design['footer_text']) }}</x-ui.form.textarea></label>
                        <fieldset class="space-y-2">
                            <legend class="mb-1 font-semibold">Show contact information</legend>
                            @foreach(\App\Modules\Billing\Services\BillingInvoiceDesign::VISIBILITY as $key => $label)
                                <input type="hidden" name="design[{{ $key }}]" value="0">
                                <label class="flex items-center gap-2"><input type="checkbox" name="design[{{ $key }}]" value="1" @checked(in_array(old('design.'.$key, $design[$key]), [true, 1, '1'], true))>{{ $label }}</label>
                            @endforeach
                        </fieldset>
                        <a href="{{ route('crm.billing.invoices.settings.edit') }}" class="text-sm font-semibold underline">Edit business details and payment instructions</a>
                    </div>
                </x-ui.card>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" formaction="{{ route('crm.billing.invoices.design.preview') }}" formtarget="invoice-design-preview" class="rounded-lg border border-slate-300 bg-white px-3 py-2 font-semibold">Preview changes</button>
                    <button type="submit" name="download" value="1" formaction="{{ route('crm.billing.invoices.design.preview') }}" formtarget="invoice-design-preview" class="rounded-lg border border-slate-300 bg-white px-3 py-2 font-semibold">Download sample</button>
                    <button type="submit" class="rounded-lg bg-slate-900 px-3 py-2 font-semibold text-white">Save design</button>
                </div>
            </form>
            <div class="min-w-0 space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-semibold">PDF preview</h2>
                    <span class="text-xs text-slate-600">Actual PDF · US Letter</span>
                </div>
                <iframe name="invoice-design-preview" title="Sample invoice PDF" src="{{ route('crm.billing.invoices.design.preview') }}" class="block h-[800px] w-full rounded-xl border border-slate-300 bg-white"></iframe>
                <p class="text-sm text-slate-600">Preview changes without saving. If your browser cannot display inline PDFs, use Download sample.</p>
            </div>
        </div>
    </div>
</x-layouts.crm>