<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commercial;
use App\Models\DemandeRetrait;
use App\Models\TransactionPortefeuilleCommercial;
use App\Services\PortefeuilleCommercial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Portefeuille des commerciaux vu par l'admin : détail, contrôle des écarts, correction. */
class PortefeuilleCommercialController extends Controller
{
    public function show(Commercial $commercial): JsonResponse
    {
        return $this->success([
            ...PortefeuilleCommercial::resume($commercial),
            'transactions' => TransactionPortefeuilleCommercial::where('commercial_id', $commercial->user_id)->latest('date_transaction')->latest('id')->limit(100)->get(),
            'retraits' => DemandeRetrait::where('user_id', $commercial->user_id)->latest('id')->limit(30)
                ->get(['id', 'montant', 'operateur', 'telephone', 'statut', 'reference', 'remarque', 'created_at', 'traite_le']),
        ]);
    }

    public function controle(): JsonResponse
    {
        $anomalies = PortefeuilleCommercial::anomalies();

        return $this->success(['coherent' => $anomalies->isEmpty(), 'anomalies' => $anomalies]);
    }

    public function corriger(Request $request, Commercial $commercial): JsonResponse
    {
        return $this->success(PortefeuilleCommercial::corriger($commercial, $request->user()));
    }
}
