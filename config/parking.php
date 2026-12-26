<?php

return [
    'assign_hours_before' => (int) env('PARKING_ASSIGN_HOURS', 7),

    // Box pilihan belum kosong sampai sekian jam sebelum datang: pakai otomatis
    'manual_fallback_hours_before' => 1,

    'late_after_minutes' => 40,
    'cancel_after_hours' => 3,
];