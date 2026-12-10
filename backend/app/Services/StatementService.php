<?php

namespace App\Services;

use App\Models\Payout;
use App\Models\ReturnRequest;
use App\Models\SponsoredCharge;
use App\Models\Statement;
use App\Models\Store;
use App\Models\SubOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StatementService
{
    /**
     * Shipments the seller has earned on but not yet been paid for:
     *  - delivered ones (escrow is released on confirmed delivery), and
     *  - shipped-then-returned ones, where the seller keeps the shipping fee that covers the return.
     */
    public function unsettledOrders(Store $store): Collection
    {
        return SubOrder::query()
            ->where('store_id', $store->id)
            ->whereNull('statement_id')
            ->where('settled_via_split', false)
            ->where(fn ($q) => $q->whereIn('status', ['delivered', 'completed'])
                ->orWhere(fn ($r) => $r->where('status', 'returned')->whereNotNull('shipped_at')->where('shipping_fee', '>', 0)))
            ->whereHas('order', fn ($query) => $query->whereIn('payment_status', ['paid', 'cod_pending']))
            ->get();
    }

    /**
     * What a shipment adds to the seller's balance. Pay-on-delivery cash is already in the
     * seller's hands, so it is netted off (leaving the commission owed to Atelier).
     */
    public static function earningFor(SubOrder $sub): float
    {
        $earned = $sub->status === 'returned' ? (float) $sub->shipping_fee : (float) $sub->vendor_earning;

        return round($earned - (float) $sub->cod_collected, 2);
    }

    /** Shipments returned after they were already paid out: their earning, less the kept shipping fee, is deducted next time. */
    public function unsettledClawbacks(Store $store): Collection
    {
        return SubOrder::query()
            ->where('store_id', $store->id)
            ->whereNotNull('statement_id')
            ->whereNull('clawback_statement_id')
            ->where('status', 'returned')
            ->get();
    }

    public static function clawbackFor(SubOrder $sub): float
    {
        return round(max(0, (float) $sub->vendor_earning - (float) $sub->shipping_fee), 2);
    }

    /** Partial returns received back by the seller and not yet deducted. */
    public function unsettledReturnDeductions(Store $store): Collection
    {
        return ReturnRequest::query()
            ->where('store_id', $store->id)
            ->where('status', 'received')
            ->where('seller_deduction', '>', 0)
            ->whereNull('clawback_statement_id')
            ->get();
    }

    public function unsettledCharges(Store $store): Collection
    {
        return SponsoredCharge::query()
            ->where('store_id', $store->id)
            ->whereNull('statement_id')
            ->get();
    }

    public function pending(Store $store): float
    {
        return $this->summary($store)['pending'];
    }

    public function summary(Store $store): array
    {
        $orders = $this->unsettledOrders($store);
        $charges = $this->unsettledCharges($store);
        $clawbacks = (float) $this->unsettledClawbacks($store)->sum(fn ($s) => self::clawbackFor($s))
            + (float) $this->unsettledReturnDeductions($store)->sum('seller_deduction');
        $delivered = $orders->where('status', '!=', 'returned');

        return [
            'pending' => round((float) $orders->sum(fn ($s) => self::earningFor($s)) - (float) $charges->sum('amount') - $clawbacks, 2),
            'sales' => round((float) $delivered->sum('subtotal'), 2),
            'commission' => round((float) $delivered->sum('commission'), 2),
            'cod_collected' => round((float) $orders->sum('cod_collected'), 2),
            'sponsored_fees' => round((float) $charges->sum('amount'), 2),
            'adjustments' => round(-$clawbacks, 2),
        ];
    }

    /**
     * Close every store whose delivered earnings still cover open charges.
     *
     * @return array<int, Statement>
     */
    public function closeOpenBalances(): array
    {
        $created = [];

        Store::query()->where('status', 'approved')->orderBy('id')->each(function (Store $store) use (&$created) {
            $statement = $this->closeStore($store);
            if ($statement) {
                $created[] = $statement;
            }
        });

        return $created;
    }

    public function closeStore(Store $store): ?Statement
    {
        return DB::transaction(function () use ($store) {
            $orders = $this->unsettledOrders($store);
            $charges = $this->unsettledCharges($store);
            $clawbacks = $this->unsettledClawbacks($store);
            $returnDeductions = $this->unsettledReturnDeductions($store);
            if ($orders->isEmpty() && $charges->isEmpty()) {
                return null;
            }

            $delivered = $orders->where('status', '!=', 'returned');
            $sales = round((float) $delivered->sum('subtotal'), 2);
            $commission = round((float) $delivered->sum('commission'), 2);
            $fees = round((float) $charges->sum('amount'), 2);
            $adjustments = round(-(float) $clawbacks->sum(fn ($s) => self::clawbackFor($s)) - (float) $returnDeductions->sum('seller_deduction'), 2);
            $net = round((float) $orders->sum(fn ($s) => self::earningFor($s)) - $fees + $adjustments, 2);

            if ($net <= 0) {
                return null;
            }

            $statement = Statement::create([
                'store_id' => $store->id,
                'period_start' => now()->startOfWeek()->toDateString(),
                'period_end' => now()->toDateString(),
                'sales' => $sales,
                'commission' => $commission,
                'sponsored_fees' => $fees,
                'adjustments' => $adjustments,
                'net' => $net,
                'status' => 'pending',
            ]);

            Payout::create([
                'store_id' => $store->id,
                'statement_id' => $statement->id,
                'amount' => $net,
                'commission' => $commission,
                'status' => 'pending',
            ]);

            SubOrder::whereIn('id', $orders->pluck('id'))->update(['statement_id' => $statement->id]);
            // Returned shipments settled only for their kept shipping fee have nothing left to claw back.
            SubOrder::whereIn('id', $orders->where('status', 'returned')->pluck('id'))->update(['clawback_statement_id' => $statement->id]);
            SponsoredCharge::whereIn('id', $charges->pluck('id'))->update(['statement_id' => $statement->id]);
            SubOrder::whereIn('id', $clawbacks->pluck('id'))->update(['clawback_statement_id' => $statement->id]);
            ReturnRequest::whereIn('id', $returnDeductions->pluck('id'))->update(['clawback_statement_id' => $statement->id]);

            return $statement->fresh();
        });
    }
}
