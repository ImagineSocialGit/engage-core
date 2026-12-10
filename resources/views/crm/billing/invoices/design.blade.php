<x-layouts.crm title="Billing" heading="Invoice design" module="billing">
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
        $previewUrl = route('crm.billing.invoices.design.preview');
    @endphp
    <div class="billing-design-workspace" data-invoice-design-workspace data-has-errors="{{ $errors->any() ? 'true' : 'false' }}" data-has-old-input="{{ session()->hasOldInput() ? 'true' : 'false' }}">
        <div class="billing-design-toolbar">
            <a href="{{ route('crm.billing.invoices.settings.edit') }}" class="text-sm font-semibold underline">Billing settings</a>
            <div class="billing-design-actions">
                <button type="button" class="billing-design-action" data-design-toggle aria-expanded="true" aria-controls="invoice-design-panel">Hide settings</button>
                <button type="submit" form="invoice-design-form" formaction="{{ $previewUrl }}" formtarget="invoice-design-preview" class="billing-design-action" data-design-refresh>Refresh preview</button>
                <button type="submit" form="invoice-design-form" formaction="{{ $previewUrl }}" formtarget="_blank" class="billing-design-action">Open PDF</button>
                <button type="submit" form="invoice-design-form" formaction="{{ $previewUrl }}" formtarget="_blank" name="download" value="1" class="billing-design-action">Download PDF</button>
                <button type="submit" form="invoice-design-form" class="billing-design-action billing-design-action--primary" data-design-save>Save design</button>
            </div>
            <span class="billing-design-status" role="status" aria-live="polite" data-design-status>Saved design sample</span>
        </div>
        @if(session('status'))
            <p role="status" class="mb-3 rounded-lg bg-green-50 p-3 text-green-800">{{ session('status') }}</p>
        @endif
        @if($errors->any())
            <div role="alert" class="mb-3 rounded-lg bg-red-50 p-4 text-red-800">
                @foreach($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif
        <p hidden data-design-preview-error role="alert" class="mb-3 whitespace-pre-line rounded-lg bg-red-50 p-3 text-sm text-red-800"></p>
        <div class="billing-design-grid">
            <aside id="invoice-design-panel" class="billing-design-panel" aria-labelledby="invoice-design-panel-title" data-design-panel>
                <div class="billing-design-panel-head">
                    <h2 id="invoice-design-panel-title" class="font-semibold">Design settings</h2>
                    <button type="button" class="billing-design-action" data-design-close>Hide</button>
                </div>
                <form id="invoice-design-form" data-design-form method="POST" action="{{ route('crm.billing.invoices.design.update') }}" enctype="multipart/form-data" class="billing-design-panel-body">
                    @csrf
                    <details class="billing-design-section" open>
                        <summary>Appearance</summary>
                        <div class="billing-design-fields">
                            @foreach($choices as $key => [$label, $options])
                                <label class="block">{{ $label }}
                                    <select name="design[{{ $key }}]" required>
                                        @foreach($options as $value => $optionLabel)
                                            <option value="{{ $value }}" @selected($oldText('design.'.$key, $design[$key]) === $value)>{{ $optionLabel }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endforeach
                            <label class="block">Accent color<input type="color" name="color" value="{{ $color }}" required></label>
                            @if(!empty($settings->branding['logo']))
                                <img src="{{ $settings->branding['logo'] }}" alt="Current invoice logo" class="max-h-20 max-w-48 object-contain">
                                <label class="flex items-center gap-2"><input type="checkbox" name="remove_logo" value="1" @checked(old('remove_logo'))>Remove current logo</label>
                            @endif
                            <label class="block">Upload logo<input type="file" name="logo" accept="image/png,image/jpeg"></label>
                            <p class="text-xs text-slate-600">PNG or JPEG, up to 256 KB and 1200 × 600 pixels. An uploaded logo replaces the current one.</p>
                        </div>
                    </details>
                    <details class="billing-design-section" @if($errors->any()) open @endif>
                        <summary>Document content</summary>
                        <div class="billing-design-fields">
                            <label class="block">Header text<textarea name="design[header_text]" rows="2" maxlength="500">{{ $oldText('design.header_text', $design['header_text']) }}</textarea></label>
                            <label class="block">Footer text<textarea name="design[footer_text]" rows="3" maxlength="500">{{ $oldText('design.footer_text', $design['footer_text']) }}</textarea></label>
                            <fieldset class="space-y-2">
                                <legend class="mb-1 font-semibold">Show contact information</legend>
                                @foreach(\App\Modules\Billing\Services\BillingInvoiceDesign::VISIBILITY as $key => $label)
                                    <input type="hidden" name="design[{{ $key }}]" value="0">
                                    <label class="flex items-center gap-2"><input type="checkbox" name="design[{{ $key }}]" value="1" @checked(in_array(old('design.'.$key, $design[$key]), [true, 1, '1'], true))>{{ $label }}</label>
                                @endforeach
                            </fieldset>
                            <a href="{{ route('crm.billing.invoices.settings.edit') }}" class="text-sm font-semibold underline">Edit business details and payment instructions</a>
                        </div>
                    </details>
                    <p class="mt-4 text-xs text-slate-600">Design changes apply to new drafts and arrangements. Existing snapshots are unchanged.</p>
                </form>
            </aside>
            <section class="billing-design-preview" aria-labelledby="invoice-design-preview-title">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <h2 id="invoice-design-preview-title" class="font-semibold">PDF preview</h2>
                    <span class="text-xs text-slate-600">Actual PDF · US Letter</span>
                </div>
                <iframe name="invoice-design-preview" title="Sample invoice PDF" data-design-preview src="{{ $previewUrl }}#view=Fit" class="billing-design-pdf"></iframe>
                <p class="mt-2 text-xs text-slate-600">Sample uses your saved business identity and payment instructions with fictional customer and service details. Changes preview automatically; only Save design persists them. If your browser cannot display PDFs inline, use Open PDF or Download PDF.</p>
                <noscript><p class="mt-2 text-sm text-slate-600">Use Refresh preview to render unsaved changes.</p></noscript>
            </section>
        </div>
    </div>
</x-layouts.crm>