<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One audited field change on a partner rate card (append-only). */
class RateCardChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['rate_card_id', 'user_id', 'field', 'old_value', 'new_value'];

    protected $casts = ['created_at' => 'datetime'];

    public function rateCard(): BelongsTo
    {
        return $this->belongsTo(PartnerRateCard::class, 'rate_card_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
