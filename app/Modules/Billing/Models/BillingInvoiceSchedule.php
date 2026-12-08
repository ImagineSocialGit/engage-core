<?php

namespace App\Modules\Billing\Models;

use App\Modules\Core\Models\Contact;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class BillingInvoiceSchedule extends Model
{
    public const KIND_RECURRING = 'recurring';
    public const KIND_INSTALLMENTS = 'installments';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELED = 'canceled';

    protected $fillable = [
        'creation_token', 'contact_id', 'created_by_user_id', 'label', 'kind', 'status', 'timezone',
        'starts_on', 'ends_on', 'next_on', 'generated_count', 'installment_count', 'recurrence', 'invoice_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'next_on' => 'immutable_date',
            'generated_count' => 'integer', 'installment_count' => 'integer',
            'recurrence' => 'array', 'invoice_snapshot' => 'array',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(BillingInvoice::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELED], true);
    }

    public function today(): string
    {
        return now($this->timezone)->toDateString();
    }
}