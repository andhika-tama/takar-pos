<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * CLOSE-1..CLOSE-5, RPT-3: one day's blind count. Made only by CloseDay. A DB trigger refuses any change to the count,
 * the float, the expected cash and the QRIS POS total; only the merchant QRIS total and a reopen may be written.
 */
#[Fillable(['business_date', 'opening_float', 'counted_cash', 'expected_cash', 'qris_pos_total', 'counted_by', 'closed_at', 'note'])]
class DayClosing extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'closed_at' => 'datetime',
            'qris_recorded_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    public function countedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    public function qrisRecordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'qris_recorded_by');
    }

    /** Opening float + Tunai sales of the date - refunds made that date (any method: refunds are drawer cash). Live. */
    public function expectedCash(): int
    {
        $totals = $this->totals();

        return $this->opening_float + $totals['tunai'] - $totals['refunds'];
    }

    /**
     * Live sums for the business date in the shop time zone. A sale belongs to its sold_at date, a correction to its
     * created_at date. sales: sales not voided; tunai: Tunai grand totals (voided too, their refund is in refunds);
     * qris: QRIS grand totals, voids left out, returns not netted; omzet: net of tax, voids and returns.
     *
     * @return array{sales: int, tunai: int, qris: int, refunds: int, omzet: int}
     */
    public function totals(): array
    {
        $timeZone = ShopSetting::current()->time_zone;
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $this->business_date->toDateString(), $timeZone);
        // With the offset, so the DB session zone cannot shift the boundary.
        $range = [$day->toIso8601String(), $day->addDay()->toIso8601String()];

        $sales = DB::selectOne("SELECT COUNT(*) FILTER (WHERE NOT v.voided) AS sales,
                COALESCE(SUM(s.grand_total) FILTER (WHERE p.method = 'tunai'), 0) AS tunai,
                COALESCE(SUM(s.grand_total) FILTER (WHERE p.method = 'qris' AND NOT v.voided), 0) AS qris,
                COALESCE(SUM(s.net_total), 0) AS net
            FROM sales s JOIN payments p ON p.sale_id = s.id
            CROSS JOIN LATERAL (SELECT EXISTS (SELECT 1 FROM sale_corrections c WHERE c.sale_id = s.id AND c.type = 'void') AS voided) v
            WHERE s.sold_at >= ? AND s.sold_at < ?", $range);
        $corrections = DB::selectOne('SELECT COALESCE(SUM(c.refund_total), 0) AS refunds,
                COALESCE((SELECT SUM(i.net_amount) FROM sale_correction_items i JOIN sale_corrections ci ON ci.id = i.sale_correction_id
                    WHERE ci.created_at >= ? AND ci.created_at < ?), 0) AS net
            FROM sale_corrections c WHERE c.created_at >= ? AND c.created_at < ?', [...$range, ...$range]);

        return [
            'sales' => (int) $sales->sales,
            'tunai' => (int) $sales->tunai,
            'qris' => (int) $sales->qris,
            'refunds' => (int) $corrections->refunds,
            'omzet' => (int) $sales->net - (int) $corrections->net,
        ];
    }

    /** CLOSE-3, RPT-3: the Owner enters or changes the merchant-app QRIS total; recorder, time and audit are kept. */
    public function recordMerchantQris(int $total, User $owner): void
    {
        if ($owner->role !== Role::Owner) {
            throw new AuthorizationException(__('Only the Owner can change the merchant QRIS total after closing.'));
        }
        $before = $this->only('qris_merchant_total', 'qris_recorded_by', 'qris_recorded_at');
        $this->forceFill(['qris_merchant_total' => $total, 'qris_recorded_by' => $owner->id, 'qris_recorded_at' => now()])->save();
        AuditLog::record('day_closing.qris_recorded', $this, $before, $this->only('qris_merchant_total', 'qris_recorded_by', 'qris_recorded_at'));
    }
}
