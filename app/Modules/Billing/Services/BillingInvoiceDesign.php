<?php

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Models\BillingInvoiceSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Bounded presentation choices; no operator-supplied HTML, CSS or resource URLs. */
final class BillingInvoiceDesign
{
    public const LAYOUTS = ['classic' => 'Classic', 'split' => 'Split header', 'centered' => 'Centered header'];
    public const FONTS = ['sans' => 'Sans serif', 'serif' => 'Serif', 'modern' => 'Helvetica'];
    public const DENSITIES = ['standard' => 'Standard', 'compact' => 'Compact'];
    public const LINE_STYLES = ['plain' => 'Plain', 'striped' => 'Alternating rows', 'accent' => 'Accent header'];
    public const VISIBILITY = [
        'issuer_email' => 'Business email', 'issuer_address' => 'Business address',
        'recipient_email' => 'Customer email', 'recipient_address' => 'Customer address',
    ];

    /** Legacy and missing snapshots retain the original presentation. */
    public static function options(?array $branding): array
    {
        $stored = $branding['design'] ?? [];
        $stored = is_array($stored) ? $stored : [];
        $result = [];
        foreach (['layout' => self::LAYOUTS, 'font' => self::FONTS, 'density' => self::DENSITIES, 'line_style' => self::LINE_STYLES] as $key => $choices) {
            $value = $stored[$key] ?? null;
            $result[$key] = is_string($value) && isset($choices[$value]) ? $value : array_key_first($choices);
        }
        foreach (['header_text', 'footer_text'] as $key) {
            $result[$key] = is_string($stored[$key] ?? null) ? $stored[$key] : '';
        }
        foreach (self::VISIBILITY as $key => $label) {
            $result[$key] = ! array_key_exists($key, $stored) || $stored[$key] !== false;
        }

        return $result;
    }

    public function validate(Request $request, bool $requireDesign = true): array
    {
        $rules = [
            'color' => [...($requireDesign ? ['required'] : ['sometimes', 'required']), 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'logo' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg', 'max:256', 'dimensions:max_width=1200,max_height=600'],
            'remove_logo' => ['nullable', 'boolean'],
        ];
        if ($requireDesign) {
            $rules['design'] = ['required', 'array:'.implode(',', array_keys(self::options(null)))];
            foreach (['layout' => self::LAYOUTS, 'font' => self::FONTS, 'density' => self::DENSITIES, 'line_style' => self::LINE_STYLES] as $key => $choices) {
                $rules['design.'.$key] = ['required', 'string', Rule::in(array_keys($choices))];
            }
            foreach (['header_text', 'footer_text'] as $key) {
                $rules['design.'.$key] = ['nullable', 'string', 'max:500'];
            }
            foreach (self::VISIBILITY as $key => $label) {
                $rules['design.'.$key] = ['required', 'boolean'];
            }
        }
        $data = Validator::make($request->all(), $rules)->validate();
        if (isset($data['design'])) {
            foreach (self::VISIBILITY as $key => $label) {
                $data['design'][$key] = (bool) $data['design'][$key];
            }
            foreach (['header_text', 'footer_text'] as $key) {
                $data['design'][$key] = trim($data['design'][$key] ?? '');
            }
        }
        if ($request->hasFile('logo')) {
            $data['logo_data'] = $this->normalizeLogo($request);
        }
        unset($data['logo']);

        return $data;
    }

    /** Apply only submitted settings, preserving design when updating general settings. */
    public function apply(?array $previous, array $data): array
    {
        $branding = $previous ?? ['color' => BillingInvoiceSettings::DEFAULT_COLOR, 'logo' => null];
        if (isset($data['color'])) {
            $branding['color'] = strtolower($data['color']);
        }
        if (isset($data['logo_data'])) {
            $branding['logo'] = $data['logo_data'];
        } elseif (! empty($data['remove_logo'])) {
            $branding['logo'] = null;
        }
        if (isset($data['design'])) {
            $branding['design'] = $data['design'];
        }

        return $branding;
    }

    private function normalizeLogo(Request $request): string
    {
        // Decode and re-encode only bounded raster images. Never fetch a logo URL.
        $bytes = file_get_contents($request->file('logo')->getRealPath());
        $image = $bytes === false ? false : @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages(['logo' => 'Unable to decode this image.']);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        try {
            $ok = imagepng($image);
            $png = ob_get_contents();
        } finally {
            ob_end_clean();
            imagedestroy($image);
        }
        if (! $ok || ! is_string($png) || strlen($png) > 524288) {
            throw ValidationException::withMessages(['logo' => 'The processed logo is too large. Use a smaller image.']);
        }

        return 'data:image/png;base64,'.base64_encode($png);
    }
}