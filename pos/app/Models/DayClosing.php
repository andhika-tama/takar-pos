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
use Illuminate\Validation\ValidationException;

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

    /** When the count was locked, in shop time: "21.04", with the date when that was not the business date itself. */
    public function closedTime(): string
    {
        $at = $this->closed_at->copy()->setTimezone(ShopSetting::current()->time_zone);

        return $at->translatedFormat($at->toDateString() === $this->business_date->toDateString() ? 'H.i' : 'j M H.i');
    }

    /** Opening float + Tunai sales of the date - refunds made that date (any method: refunds are drawer cash), as at closed_at. */
    public function expectedCash(): int
    {
        $totals = $this->totals();

        return $this->opening_float + $totals['tunai'] - $totals['refunds'];
    }

    /**
     * Sums for the business date in the shop time zone, as they stood at closed_at (sales received and corrections made
     * by then), so they always match the stored count. Later rows are Task 32's "masuk setelah tutup".
     * A sale belongs to its sold_at date, a correction to its created_at date. sales: sales not voided;
     * tunai: Tunai grand totals (voided too, their refund is in refunds); qris: QRIS grand totals, voids and returns
     * not netted (every refund is drawer cash, already out of the expected cash); omzet: net of tax, voids and returns.
     *
     * @return array{sales: int, tunai: int, qris: int, refunds: int, omzet: int}
     */
    public function totals(): array
    {
        $range = $this->dayRange();
        $closedAt = $this->closed_at->toIso8601String();

        $sales = DB::selectOne("SELECT COUNT(*) FILTER (WHERE NOT v.voided) AS sales,
                COALESCE(SUM(s.grand_total) FILTER (WHERE p.method = 'tunai'), 0) AS tunai,
                COALESCE(SUM(s.grand_total) FILTER (WHERE p.method = 'qris'), 0) AS qris,
                COALESCE(SUM(s.net_total), 0) AS net
            FROM sales s JOIN payments p ON p.sale_id = s.id
            CROSS JOIN LATERAL (SELECT EXISTS (SELECT 1 FROM sale_corrections c
                WHERE c.sale_id = s.id AND c.type = 'void' AND c.created_at <= ?) AS voided) v
            WHERE s.sold_at >= ? AND s.sold_at < ? AND s.received_at <= ?", [$closedAt, ...$range, $closedAt]);
        $corrections = DB::selectOne('SELECT COALESCE(SUM(c.refund_total), 0) AS refunds,
                COALESCE((SELECT SUM(i.net_amount) FROM sale_correction_items i JOIN sale_corrections ci ON ci.id = i.sale_correction_id
                    WHERE ci.created_at >= ? AND ci.created_at < ? AND ci.created_at <= ?), 0) AS net
            FROM sale_corrections c WHERE c.created_at >= ? AND c.created_at < ? AND c.created_at <= ?', [...$range, $closedAt, ...$range, $closedAt]);

        return [
            'sales' => (int) $sales->sales,
            'tunai' => (int) $sales->tunai,
            'qris' => (int) $sales->qris,
            'refunds' => (int) $corrections->refunds,
            'omzet' => (int) $sales->net - (int) $corrections->net,
        ];
    }

    /**
     * OFF-4, plan D23: Tunai sales of this business date made before the count was locked that reached the server after it
     * (offline sales synced late), even if voided later (that refund belongs to the void's own date). The stored count and expected cash never change; the screen adds these to the expected cash.
     *
     * @return array{count: int, total: int}
     */
    public function lateTunai(): array
    {
        $late = DB::selectOne("SELECT COUNT(*) AS count, COALESCE(SUM(s.grand_total), 0) AS total
            FROM sales s JOIN payments p ON p.sale_id = s.id
            WHERE p.method = 'tunai' AND s.sold_at >= ? AND s.sold_at < ? AND s.sold_at <= ? AND s.received_at > ?",
            [...$this->dayRange(), $this->closed_at->toIso8601String(), $this->closed_at->toIso8601String()]);

        return ['count' => (int) $late->count, 'total' => (int) $late->total];
    }

    /** @return array{0: string, 1: string} the business date's start and end in the shop zone, with the offset so the DB session zone cannot shift them */
    private function dayRange(): array
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $this->business_date->toDateString(), ShopSetting::current()->time_zone);

        return [$day->toIso8601String(), $day->addDay()->toIso8601String()];
    }

    /**
     * CLOSE-3, RPT-3: the Owner enters or changes the merchant-app QRIS total; recorder, time and audit are kept.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function recordMerchantQris(int $total, User $owner): void
    {
        if ($owner->role !== Role::Owner) {
            throw new AuthorizationException(__('Only the Owner can change the merchant QRIS total after closing.'));
        }
        $fields = ['qris_merchant_total', 'qris_recorded_by', 'qris_recorded_at'];

        DB::transaction(function () use ($total, $owner, $fields) {
            // Locked and re-read: this object may be stale if someone reopened the closing meanwhile.
            $row = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            if ($row->reopened_at !== null) {
                throw ValidationException::withMessages(['qris_merchant_total' => __('This closing is already reopened.')]);
            }
            $before = $row->only($fields);
            $row->forceFill(['qris_merchant_total' => $total, 'qris_recorded_by' => $owner->id, 'qris_recorded_at' => now()])->save();
            AuditLog::record('day_closing.qris_recorded', $row, $before, $row->only($fields));
        });
        $this->refresh();
    }
}
