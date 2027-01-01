<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreditNote extends Model
{
    use HasUlids;

    /** Statuses that hold the balance of the invoice. `unknown`: sent, but SUNAT's answer was lost. */
    public const ACTIVE_STATUSES = ['processing', 'unknown', 'accepted'];

    /** `sunat_code` of an `error` note that failed before anything was sent. */
    public const NOT_SENT = 'NOT_SENT';

    /** `sunat_code` of an `error` note that SUNAT confirmed it does not have. */
    public const NOT_REGISTERED = 'NOT_REGISTERED';

    /** A note left in `processing` for longer than this lost its request: nobody is waiting for SUNAT any more. */
    public const PROCESSING_MINUTES = 10;

    /** SUNAT's «it does not have it» counts for a new number only this long after the last delivery: it may arrive late. */
    public const LATE_DELIVERY_MINUTES = 5;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date:Y-m-d',
            'subtotal' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
            'outstanding_amount' => 'decimal:2',
            'installments' => 'array',
            'sunat_notes' => 'array',
            'issued_at' => 'datetime',
            'resent_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'already_registered_at' => 'datetime',
            'recovered_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CreditNoteItem::class)->orderBy('position');
    }

    /**
     * Whether an error code proves that SUNAT did not register the note. Anything else (a cut connection, an
     * unreadable answer, SUNAT's own «cannot answer» codes 0100, 0109, 0130-0138 and 02xx) proves nothing.
     */
    public static function provesNotIssued(?string $code): bool
    {
        return in_array($code, [self::NOT_SENT, self::NOT_REGISTERED], true)
            || preg_match('/^(010[1-8]|011[1-3]|01[5-9]\d|0[34]\d\d|[123]\d{3})$/', (string) $code) === 1;
    }

    /** SUNAT may have accepted it and we do not know. Includes the `error` notes stored before `unknown` existed. */
    public function isUnverified(): bool
    {
        return match ($this->status) {
            'unknown' => true,
            'error' => ! self::provesNotIssued($this->sunat_code)
                || ($this->isMissingAtSunat() && ! $this->wasCheckedAfterLateDelivery()),
            'processing' => $this->updated_at->lt(now()->subMinutes(self::PROCESSING_MINUTES)),
            default => false,
        };
    }

    /** SUNAT confirmed it does not have it, even if it was sent again since and refused. Its number can be sent again. */
    public function isMissingAtSunat(): bool
    {
        return $this->status === 'error'
            && ($this->sunat_code === self::NOT_REGISTERED || ($this->resent_at !== null && self::provesNotIssued($this->sunat_code)));
    }

    private function wasCheckedAfterLateDelivery(): bool
    {
        $sentAt = $this->resent_at ?? $this->created_at;

        return $this->last_checked_at !== null
            && $this->last_checked_at->gte($sentAt->copy()->addMinutes(self::LATE_DELIVERY_MINUTES));
    }

    public function getNumberAttribute(): string
    {
        return $this->series.'-'.str_pad((string) $this->correlative, 8, '0', STR_PAD_LEFT);
    }
}
