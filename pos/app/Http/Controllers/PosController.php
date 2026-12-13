<?php

namespace App\Http\Controllers;

use App\Support\TillCatalog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** SELL-10, SELL-11: the till page, with its catalog embedded as JSON. */
class PosController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('pos', ['catalog' => TillCatalog::for($request->user())]);
    }
}
