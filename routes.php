<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Kintai\Bundles\ShiftSwap\Http\ReponseCollegueController;

// Chargé dans le groupe du noyau : préfixe /extensions/shift-swap, noms bundle.shift-swap.*, middlewares web, auth et bundle.
// Le dépôt et le traitement des demandes (gérant) sont les écrans du moteur de demandes du noyau (/demandes) ; ici,
// seulement la réponse du collègue, que le moteur ne connaît pas.
Route::get('/echanges', [ReponseCollegueController::class, 'index'])->middleware('permission:shift_swap.view')->name('index');
Route::post('/echanges/{demande}/accepter', [ReponseCollegueController::class, 'accepter'])->middleware('permission:shift_swap.view')->whereNumber('demande')->name('echanges.accepter');
Route::post('/echanges/{demande}/refuser', [ReponseCollegueController::class, 'refuser'])->middleware('permission:shift_swap.view')->whereNumber('demande')->name('echanges.refuser');
