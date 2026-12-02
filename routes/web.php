<?php

use App\Http\Controllers\LandingController;
use App\Http\Controllers\QrRedirectController;
use Illuminate\Support\Facades\Route;

// Page d'accueil publique d'Ordi'Space : présentation + accès à chaque plateforme.
Route::get('/', LandingController::class);

// Affiche QR d'un commerce recruté (système QR Commerces) → plateforme client, avec le parrain du commerçant.
Route::get('qr/{qrIdentifier}', QrRedirectController::class)->where('qrIdentifier', '[A-Za-z0-9-]+')->middleware('throttle:120,1');
