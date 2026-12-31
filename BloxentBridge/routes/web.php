<?php

use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Servers\BloxentBridge\Door;

// The panel signs what it says, so it needs neither a session nor the form token.
Route::post('/bridge/shop/{word}', [Door::class, 'shop'])->where('word', 'hello|told|enter')->name('bxbridge.shop');
Route::middleware(['web', 'throttle:bxbridge'])->group(function (): void {
    Route::get('/bridge/in', [Door::class, 'in'])->name('bxbridge.in');
    Route::middleware('auth')->group(function (): void {
        Route::get('/bridge/joined', [Door::class, 'joined'])->name('bxbridge.joined');
        Route::get('/bridge/open/{service}', [Door::class, 'open'])->name('bxbridge.open')->whereNumber('service');
        Route::get('/bridge/join/{service}', [Door::class, 'join'])->name('bxbridge.join')->whereNumber('service');
    });
});
