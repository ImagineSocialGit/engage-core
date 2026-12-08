<?php

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;

final class BillingInvoiceSettings extends Model
{
    public const PROFILE_ID = 1;
    public const DEFAULT_COLOR = '#172033';

    protected $table = 'billing_invoice_settings';
    public $incrementing = false;
    protected $fillable = ['id', 'issuer', 'terms', 'due_days', 'branding', 'services'];

    protected function casts(): array
    {
        return [
            'issuer' => 'array',
            'due_days' => 'integer',
            'branding' => 'array',
            'services' => 'array',
        ];
    }

    public static function current(): self
    {
        return self::query()->find(self::PROFILE_ID) ?? new self([
            'id' => self::PROFILE_ID,
            'issuer' => config('billing.invoice_issuer', []),
            'terms' => config('billing.invoice_terms'),
            'due_days' => null,
            'branding' => ['color' => self::DEFAULT_COLOR, 'logo' => null],
            'services' => [],
        ]);
    }
}