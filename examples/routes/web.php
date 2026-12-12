<?php

use App\Http\Controllers\CustomerController;
use Illuminate\Support\Facades\Route;

// Same controller serves humans and agents. Embassy selects format:
// browser -> normal app response, AI user-agent -> agent HTML,
// /customers/42.md or Accept: text/markdown -> agent markdown.
Route::middleware(['embassy.format', 'embassy.page:customers.show'])
    ->get('/customers/{customer}', [CustomerController::class, 'show'])
    ->name('customers.show');

// Agent form submits: embassy.token AFTER auth + throttle so 401/429
// do not burn the one-time token. Parameters name the NYML page + form
// owner so validation failures re-render the form with a fresh token.
Route::post('/customers/{customer}/payments', [CustomerController::class, 'storePayment'])
    ->name('payments.store')
    ->middleware(['auth', 'throttle:60,1', 'embassy.token:customers.show,payment']);

// Also register the .md stripper globally in bootstrap/app.php:
//
//   ->withMiddleware(function (Middleware $middleware) {
//       $middleware->prepend(
//           \Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware::class
//       );
//   })
