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

    /** Detect stale edit forms, including issuance and status transitions. */
    public function editRevision(): string
    {
        return hash('sha256', serialize($this->getRawOriginal()));
    }

    public function editStartDate(): string
    {
        return $this->generated_count > 0
            ? ($this->next_on?->toDateString() ?? $this->starts_on->toDateString())
            : $this->starts_on->toDateString();
    }

    public function financialTermsLocked(): bool
    {
        return $this->kind === self::KIND_INSTALLMENTS && $this->generated_count > 0;
    }

    public function today(): string
    {
        return now($this->timezone)->toDateString();
    }
}