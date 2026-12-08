<?php

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class BillingManualPaymentMethod extends Model
{
    protected $table = 'billing_manual_payment_methods';
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['key', 'label', 'active', 'sort_order', 'reference_required'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'sort_order' => 'integer', 'reference_required' => 'boolean'];
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('key');
    }

    /** Historical labels for entries recorded before method snapshots existed. Never use current settings for these. */
    public static function recordedLabel(array $meta): string
    {
        if (is_string($meta['method_label'] ?? null) && $meta['method_label'] !== '') {
            return $meta['method_label'];
        }

        return match ($meta['method'] ?? null) {
            'check' => 'Check',
            'cash' => 'Cash',
            'ach' => 'ACH transfer',
            'wire' => 'Wire transfer',
            'external' => 'Externally processed payment',
            'other' => 'Other',
            default => 'Manual payment',
        };
    }
}