<?php

use Carbon\CarbonInterface;

if (! function_exists('angka')) {
    function angka(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }
}

if (! function_exists('rupiah')) {
    function rupiah(int $amount): string
    {
        return 'Rp'.angka($amount);
    }
}

if (! function_exists('waktu')) {
    /** A moment in the shop's time zone, as DESIGN.md writes it: Sen, 8 Nov 2026 14.05. */
    function waktu(CarbonInterface $at, string $timeZone): string
    {
        return $at->copy()->setTimezone($timeZone)->translatedFormat('D, j M Y H.i');
    }
}
