<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PublicSlotController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\SlotController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Login dengan username dan PIN
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware('auth:sanctum')->group(function () {
    // Cek akun yang sedang login
    Route::get('/me', [AuthController::class, 'me']);
    // Logout di perangkat ini
    Route::post('/logout', [AuthController::class, 'logout']);
});

// Denah customer tanpa login (kode dan status box saja)
Route::get('/public/slots', [PublicSlotController::class, 'index'])->middleware(['throttle:public', 'assign']);

Route::middleware(['auth:sanctum', 'role:admin,satpam', 'assign'])->group(function () {
    // Denah lengkap untuk admin dan satpam
    Route::get('/slots', [SlotController::class, 'index']);
});

Route::middleware(['auth:sanctum', 'role:satpam', 'assign'])->group(function () {
    // Satpam mengisi atau mengosongkan box yang tidak dipesan
    Route::put('/slots/{slot}/status', [SlotController::class, 'updateStatus']);
});

Route::middleware(['auth:sanctum', 'role:admin'])->group(function () {
    // Daftar akun
    Route::get('/users', [UserController::class, 'index']);
    // Tambah akun
    Route::post('/users', [UserController::class, 'store']);
    // Ubah akun
    Route::put('/users/{user}', [UserController::class, 'update']);
    // Hapus akun
    Route::delete('/users/{user}', [UserController::class, 'destroy']);

    // Daftar reservasi, bisa difilter per tanggal (?date=YYYY-MM-DD)
    Route::get('/reservations', [ReservationController::class, 'index'])->middleware('assign');
    // Tambah reservasi mobil atau motor
    Route::post('/reservations', [ReservationController::class, 'store']);
    // Edit reservasi yang masih menunggu
    Route::put('/reservations/{reservation}', [ReservationController::class, 'update'])->middleware('assign');
    // Tombol Tiba
    Route::post('/reservations/{reservation}/arrive', [ReservationController::class, 'arrive'])->middleware('assign');
    // Tombol Batal (data tidak dihapus)
    Route::delete('/reservations/{reservation}', [ReservationController::class, 'destroy'])->middleware('assign');
});