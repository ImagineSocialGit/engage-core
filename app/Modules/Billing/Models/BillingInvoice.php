<?php

namespace App\Modules\Billing\Models;

use App\Modules\Core\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingInvoice extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_ISSUED = 'issued';
    public const STATUS_PARTIALLY_PAID = 'partially_paid';
    public const STATUS_OVERDUE = 'overdue';
    public const STATUS_PAID = 'paid';

    protected $fillable = [
        'contact_id', 'billing_payment_request_id', 'number', 'currency', 'total_cents',
        'issuer', 'recipient', 'line_items', 'due_date', 'terms', 'issue_date', 'issued_at', 'branding',
    ];

    protected function casts(): array
    {
        return [
            'total_cents' => 'integer',
            'issuer' => 'array',
            'recipient' => 'array',
            'line_items' => 'array',
            'branding' => 'array',
            'due_date' => 'immutable_date',
            'issue_date' => 'immutable_date',
            'issued_at' => 'immutable_datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(BillingPaymentRequest::class, 'billing_payment_request_id');
    }

    public function isDraft(): bool
    {
        return $this->issued_at === null;
    }

    public function status(): string
    {
        if ($this->isDraft()) {
            return self::STATUS_DRAFT;
        }

        if ($this->paymentRequest->isSettled()) {
            return self::STATUS_PAID;
        }

        if ($this->due_date->toDateString() < self::today()) {
            return self::STATUS_OVERDUE;
        }

        return $this->paymentRequest->paid_cents > 0
            ? self::STATUS_PARTIALLY_PAID : self::STATUS_ISSUED;
    }

    public static function filters(): array
    {
        return [
            'all' => 'All invoices',
            'outstanding' => 'Outstanding',
            'partially_paid' => 'Partially paid',
            'overdue' => 'Overdue',
            'paid' => 'Paid',
            'draft' => 'Drafts',
        ];
    }

    /** Partial payment and overdue are overlapping filters, not stored states. */
    public function scopePaymentFilter(Builder $query, string $filter): Builder
    {
        if ($filter === 'all') {
            return $query;
        }
        if ($filter === 'draft') {
            return $query->whereNull('issued_at');
        }
        $query->whereNotNull('issued_at');
        if ($filter === 'paid') {
            return $query->whereHas('paymentRequest', fn (Builder $request) => $request
                ->where('status', BillingPaymentRequest::STATUS_SETTLED)
                ->whereColumn('paid_cents', '>=', 'total_cents'));
        }
        $query->whereHas('paymentRequest', function (Builder $request) use ($filter): void {
            $request->whereColumn('paid_cents', '<', 'total_cents');
            if ($filter === 'partially_paid') {
                $request->where('paid_cents', '>', 0);
            }
        });
        if ($filter === 'overdue') {
            $query->where('due_date', '<', self::today());
        }

        return $query;
    }

    public function statusLabel(): string
    {
        return ucfirst(str_replace('_', ' ', $this->status()));
    }

    public function outstandingCents(): ?int
    {
        return $this->isDraft() ? null : $this->paymentRequest->outstandingCents();
    }

    public static function today(): string
    {
        return now(config('client.timezone', 'UTC'))->toDateString();
    }

    public function brandColor(): string
    {
        $color = $this->branding['color'] ?? null;

        return is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $color)
            ? $color : BillingInvoiceSettings::DEFAULT_COLOR;
    }

    public function brandLogo(): ?string
    {
        $logo = $this->branding['logo'] ?? null;

        return is_string($logo) && strlen($logo) <= 700000
            && preg_match('~^data:image/png;base64,[A-Za-z0-9+/]+={0,2}$~D', $logo)
            ? $logo : null;
    }

    // Caller validates the decimal-string format before conversion.
    public static function parseCents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    public static function formatCents(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}