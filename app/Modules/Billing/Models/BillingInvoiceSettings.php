<?php

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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

    /** Call inside a transaction before modifying the singleton. */
    public static function lockCurrent(): self
    {
        $defaults = self::current();
        DB::table($defaults->getTable())->insertOrIgnore([
            'id' => self::PROFILE_ID,
            'issuer' => json_encode($defaults->issuer, JSON_THROW_ON_ERROR),
            'terms' => $defaults->terms,
            'due_days' => $defaults->due_days,
            'branding' => json_encode($defaults->branding, JSON_THROW_ON_ERROR),
            'services' => json_encode($defaults->services, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return self::query()->lockForUpdate()->findOrFail(self::PROFILE_ID);
    }
}