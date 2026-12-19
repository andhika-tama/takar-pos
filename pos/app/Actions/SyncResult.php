<?php

namespace App\Actions;

use App\Models\Sale;
use App\Models\StockGap;

/** What SyncOfflineSale did with one offline sale. reason_code is one of RejectedSync's codes when rejected. */
final readonly class SyncResult
{
    public const CREATED = 'created';

    public const DUPLICATE = 'duplicate';

    public const REJECTED = 'rejected';

    /** @param  list<StockGap>  $gaps  the stock gaps the sale opened */
    public function __construct(
        public string $status,
        public ?Sale $sale = null,
        public array $gaps = [],
        public ?string $reason_code = null,
    ) {}
}
