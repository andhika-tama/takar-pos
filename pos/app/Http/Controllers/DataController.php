<?php

namespace App\Http\Controllers;

use App\Models\ShopSetting;
use App\Support\Backup;
use App\Support\ExportCsv;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** DATA-1, OPS-3: the Owner's "Data & cadangan" page. No feature is ever switched off for a shop (DATA-3). */
class DataController extends Controller
{
    public function index(): View
    {
        $latest = Backup::latest();

        return view('data', [
            'timeZone' => ShopSetting::current()->time_zone,
            'warning' => Backup::warning(),
            'lastAt' => Backup::lastSuccessfulAt(),
            'backupSize' => $latest ? self::size(filesize($latest)) : null,
            'tables' => DB::table('pg_tables')->where('schemaname', 'public')->count(),
        ]);
    }

    public function latestBackup(): BinaryFileResponse
    {
        $latest = Backup::latest() ?? abort(404);

        return response()->download($latest, basename($latest));
    }

    public function csv(): BinaryFileResponse
    {
        return response()->download(ExportCsv::zip(), 'takar-data-'.now(ShopSetting::current()->time_zone)->format('Ymd-His').'.zip')
            ->deleteFileAfterSend();
    }

    /** 2560 bytes is "2,5 KB": one decimal from KB up, with the Indonesian decimal comma. */
    private static function size(int $bytes): string
    {
        $step = $bytes < 1024 ? 0 : min(3, (int) floor(log($bytes, 1024)));

        return number_format($bytes / 1024 ** $step, $step ? 1 : 0, ',', '.').' '.['B', 'KB', 'MB', 'GB'][$step];
    }
}
