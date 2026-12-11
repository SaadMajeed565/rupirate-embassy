<?php

use App\Http\Controllers\CustomerController;
use Illuminate\Support\Facades\Route;

// Same controller serves humans and agents. Format is negotiated:
// browser -> Inertia, AI user-agent -> agent HTML,
// /customers/42.md or Accept: text/markdown -> agent markdown.
Route::get('/customers/{customer}', [CustomerController::class, 'show'])
    ->name('customers.show');

// Agent form submits: negotiate.token AFTER auth + throttle so 401/429
// do not burn the one-time token. Parameters name the NYML page + form
// owner so validation failures re-render the form with a fresh token.
Route::post('/customers/{customer}/payments', [CustomerController::class, 'storePayment'])
    ->name('payments.store')
    ->middleware(['auth', 'throttle:60,1', 'negotiate.token:customers.show,payment']);

// Also register the .md stripper globally in bootstrap/app.php:
//
//   ->withMiddleware(function (Middleware $middleware) {
//       $middleware->prepend(
//           \Rupirate\Negotiate\Http\Middleware\NegotiateFormatMiddleware::class
//       );
//   })
