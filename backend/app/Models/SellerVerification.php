<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A seller's identity documents. NIN/BVN are encrypted at rest and only ever serialised
 * masked; the document images live on the private disk and are streamed to admins.
 */
class SellerVerification extends Model
{
    public const ID_TYPES = ['nin_slip', 'drivers_licence', 'passport', 'voters_card'];

    public const ID_TYPE_LABELS = [
        'nin_slip' => 'NIN slip',
        'drivers_licence' => "Driver's licence",
        'passport' => 'International passport',
        'voters_card' => "Voter's card",
    ];

    protected $fillable = [
        'store_id', 'nin', 'bvn', 'nin_hash', 'bvn_hash', 'id_document_type', 'id_document_path',
        'cac_number', 'cac_document_path', 'status', 'rejection_reason', 'submitted_at',
        'reviewed_by', 'reviewed_at', 'verification_report', 'verified_by', 'verified_at',
    ];

    protected $hidden = ['nin', 'bvn', 'nin_hash', 'bvn_hash', 'id_document_path', 'cac_document_path'];

    protected $appends = ['nin_masked', 'bvn_masked', 'has_cac_document', 'id_document_label'];

    protected $casts = [
        'nin' => 'encrypted',
        'bvn' => 'encrypted',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'verified_at' => 'datetime',
        'verification_report' => 'array',
    ];

    /** Keyed hash for duplicate detection (the app key keeps it from being reversed by brute force). */
    public static function fingerprint(?string $number): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $number);

        return $digits === '' ? null : hash_hmac('sha256', $digits, (string) config('app.key'));
    }

    public static function mask(?string $number): ?string
    {
        if (! $number) {
            return null;
        }

        return str_repeat('*', max(0, strlen($number) - 4)).substr($number, -4);
    }

    public function getNinMaskedAttribute(): ?string
    {
        return self::mask($this->nin);
    }

    public function getBvnMaskedAttribute(): ?string
    {
        return self::mask($this->bvn);
    }

    public function getHasCacDocumentAttribute(): bool
    {
        return (bool) $this->cac_document_path;
    }

    public function getIdDocumentLabelAttribute(): ?string
    {
        return self::ID_TYPE_LABELS[$this->id_document_type] ?? null;
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
