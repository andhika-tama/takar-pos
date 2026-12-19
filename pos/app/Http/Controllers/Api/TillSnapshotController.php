<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\TillCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** OFF-1, OFF-11: the same catalog GET /pos embeds, as JSON, so a till can refresh it whenever it is online. */
class TillSnapshotController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(TillCatalog::for($request->user()));
    }
}
