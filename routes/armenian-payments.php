<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use OonaTools\ArmenianPayments\Http\Controllers\CallbackController;

Route::match(['GET', 'POST'], '/{driver}/callback', [CallbackController::class, 'callback'])
    ->where('driver', '[a-z0-9_-]+')
    ->name('armenian-payments.callback');

Route::match(['GET', 'POST'], '/{driver}/return', [CallbackController::class, 'return'])
    ->where('driver', '[a-z0-9_-]+')
    ->name('armenian-payments.return');
