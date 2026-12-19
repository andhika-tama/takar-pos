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
        $id = strtolower($data['id']);

        $device = Device::findOrNew($id);
        $device->id = $id;
        $device->user_id = $request->user()->id;
        // A known device keeps its label unless a new one is sent.
        $device->label = $data['label'] ?? $device->label ?? __('Device :code', ['code' => strtoupper(substr($id, 0, 4))]);
        $device->last_seen_at = now();
        $created = ! $device->exists;
        $device->save();

        return response()->json(['id' => $device->id, 'label' => $device->label], $created ? 201 : 200);
    }
}
