<?php

use App\Http\Controllers\PaymentReturnController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json(['name' => config('app.name'), 'version' => 'v1', 'docs' => url('/api/v1')]));

// Retour du navigateur après la page de l’opérateur (JEKO_RETURN_URL = https://<hôte>/paiement/retour).
Route::get('/paiement/retour', PaymentReturnController::class)->name('payments.return');
