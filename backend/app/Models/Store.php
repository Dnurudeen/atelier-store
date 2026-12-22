<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Store extends Model
{
    protected $fillable = [
        'user_id', 'name', 'slug', 'logo', 'banner', 'bio', 'location',
        'status', 'status_reason', 'shipping_fee', 'accepts_pay_on_delivery', 'on_holiday', 'holiday_until', 'holiday_message', 'rating', 'bank_name', 'account_number',
        'account_name', 'paystack_subaccount_code',
    ];

    /** Payout details are private: never serialise them on public endpoints. */
    public const PRIVATE_FIELDS = ['bank_name', 'account_number', 'account_name', 'paystack_subaccount_code'];

    protected $hidden = self::PRIVATE_FIELDS;

    protected $appends = ['holiday_active'];

    public function getHolidayActiveAttribute(): bool
    {
        return $this->isOnHoliday();
    }

    protected $casts = [
        'shipping_fee' => 'decimal:2',
        'accepts_pay_on_delivery' => 'boolean',
        'on_holiday' => 'boolean',
        'holiday_until' => 'date:Y-m-d',
        'rating' => 'decimal:2',
    ];

    /** Reveal payout details (owner / admin views only), with the account number masked. */
    public function withPrivateDetails(bool $mask = true): static
    {
        $this->makeVisible(self::PRIVATE_FIELDS);
        if ($mask && $this->account_number) {
            $this->setAttribute('account_number_masked', str_repeat('*', max(0, strlen($this->account_number) - 4)).substr($this->account_number, -4));
        }

        return $this;
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /** Holiday mode is on and its end date (if any) hasn't passed. */
    public function isOnHoliday(): bool
    {
        return (bool) $this->on_holiday
            && (! $this->holiday_until || $this->holiday_until->endOfDay()->isFuture());
    }

    /** Approved and not on holiday: shoppers can buy from this store. */
    public function isSelling(): bool
    {
        return $this->isApproved() && ! $this->isOnHoliday();
    }

    /** Stores shoppers can buy from (approved, not on an active holiday). */
    public function scopeSelling(Builder $query): Builder
    {
        return $query->where('status', 'approved')
            ->where(fn (Builder $q) => $q->where('on_holiday', false)
                ->orWhere(fn (Builder $h) => $h->whereNotNull('holiday_until')->where('holiday_until', '<', now()->toDateString())));
    }

    public function verification(): HasOne
    {
        return $this->hasOne(SellerVerification::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function subOrders(): HasMany
    {
        return $this->hasMany(SubOrder::class);
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'store_follows')->withTimestamps();
    }

    public function reviews(): HasManyThrough
    {
        return $this->hasManyThrough(Review::class, Product::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }
}
