<?php

declare(strict_types=1);

use App\Http\Controllers\ReservationController;
use App\Http\Controllers\TripController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('trips.index'));

Route::get('/trips', [TripController::class, 'index'])->name('trips.index');
Route::get('/trips/{trip}', [TripController::class, 'show'])->name('trips.show');
Route::post('/trips/{trip}/evaluations', [TripController::class, 'storeEvaluation'])->name('trips.evaluations.store');

Route::post('/reservations', [ReservationController::class, 'store'])->name('reservations.store');
Route::patch('/reservations/{reservation}/cancel', [ReservationController::class, 'cancel'])->name('reservations.cancel');
Route::post('/reservations/{reservation}/attendance', [ReservationController::class, 'markAttendance'])->name('reservations.attendance');
