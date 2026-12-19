<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Register or touch a device: 201 when new, 200 when known. */
class DeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid'], 'label' => ['nullable', 'string', 'max:40']]);

        $device = Device::touchFor($data['id'], $request->user(), $data['label'] ?? null);

        return response()->json(['id' => $device->id, 'label' => $device->label], $device->wasRecentlyCreated ? 201 : 200);
    }
}
