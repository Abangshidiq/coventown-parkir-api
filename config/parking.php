<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Jendela pemilihan box otomatis
    |--------------------------------------------------------------------------
    | Berapa jam sebelum jam datang, sistem mulai memilihkan box untuk reservasi.
    */
    'assign_hours_before' => (int) env('PARKING_ASSIGN_HOURS', 7),

    /*
    |--------------------------------------------------------------------------
    | Batas waktu tunggu pelanggan
    |--------------------------------------------------------------------------
    | Berapa menit setelah jam datang box dikosongkan otomatis kalau tidak ada
    | yang mengubahnya (satpam atau admin).
    */
    'grace_minutes' => (int) env('PARKING_GRACE_MINUTES', 40),

];