<?php

namespace App\Http\Controllers\Api;

use App\Actions\SyncOfflineSale;
use App\Actions\SyncResult;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\RejectedSync;
use App\Support\CheckoutRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** OFF-4, OFF-9: POST /api/sync/sales, one queued offline sale. 201 recorded, 200 key known, 422 refused. */
class SyncSalesController extends Controller
{
    /** What the device shows for each refusal. */
    public const MESSAGES = [
        RejectedSync::PRICE_MISMATCH => 'The prices did not match the prices at the time of sale.',
        RejectedSync::PROMO_MISMATCH => 'The promo did not match the promo at the time of sale.',
        RejectedSync::DISCOUNT_LIMIT => 'The discount was above the limit at the time of sale.',
        RejectedSync::UNKNOWN_PRODUCT => 'A product was not on sale at the time of sale.',
        RejectedSync::INVALID_PAYLOAD => 'The sale data is not valid.',
    ];

    /** The only top-level keys: anything else (a customer name, a phone number) is refused, never stored (no customer data). */
    private const KEYS = ['checkout_key', 'device_id', 'sold_at', 'cashier_id', 'lines', 'transaction_discount', 'payment', 'client_total'];

    public function __invoke(Request $request, SyncOfflineSale $sync): JsonResponse
    {
        $input = $request->all();
        $validator = Validator::make($input, [
            ...CheckoutRules::for($input),
            'device_id' => ['required', 'uuid'],
            'sold_at' => [
                'required', 'string', 'regex:/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/',
                // Shape alone lets 2026-13-45T99:99:99Z through to a parse error (a 500). date_format cannot be used: it re-formats Z as +00:00.
                function ($attribute, $value, $fail) {
                    foreach (['Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s.uP'] as $format) {
                        if (\DateTime::createFromFormat($format, $value) && ! (\DateTime::getLastErrors()['warning_count'] ?? 0)) {
                            return;
                        }
                    }
                    $fail(__('This field is not accepted.'));
                },
            ],
            'cashier_id' => ['required', 'integer:strict'],
            'lines.*' => ['array:product_unit_id,quantity,unit_price,promo_id,manual_discount'],
            'lines.*.unit_price' => ['required', 'integer:strict', 'min:0', 'max:1000000000000'],
            'payment' => ['required', 'array:method,paid,confirmed,reference'],
        ]);
        $validator->after(function ($validator) use ($input) {
            foreach (array_diff(array_keys($input), self::KEYS) as $key) {
                $validator->errors()->add($key, __('This field is not accepted.'));
            }
        });

        // Not stored in rejected_syncs: the body may itself carry the fields that are refused.
        if ($validator->fails()) {
            return response()->json([
                'status' => SyncResult::REJECTED,
                'reason_code' => RejectedSync::INVALID_PAYLOAD,
                'message' => __(self::MESSAGES[RejectedSync::INVALID_PAYLOAD]),
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $result = $sync->handle($data, Device::touchFor($data['device_id'], $request->user()), $request->user());

        if ($result->status === SyncResult::REJECTED) {
            return response()->json([
                'status' => SyncResult::REJECTED,
                'reason_code' => $result->reason_code,
                'message' => __(self::MESSAGES[$result->reason_code]),
            ], 422);
        }

        return response()->json([
            'status' => $result->status,
            'sale_id' => $result->sale->id,
            'number' => $result->sale->number,
            'receipt_url' => route('sales.receipt', $result->sale),
        ], $result->status === SyncResult::CREATED ? 201 : 200);
    }
}
