<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\JournalAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Journal d'audit (Paramètres → Journal d'audit) : qui a fait quoi, quand et
 * sur quoi, dans toute la plateforme. Lecture seule, réservé au super-admin
 * (le journal couvre tous les espaces, y compris les actions des autres admins).
 *
 * Filtres : `q` (texte de l'action ou du détail, n° de commande), `action`,
 * `role` (rôle de l'acteur), `date_debut` / `date_fin`.
 */
class JournalAuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->administrateur?->est_super_admin ?? true, 403, 'Réservé au super-admin.');

        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'string', 'max:30'],
            'date_debut' => ['nullable', 'date'],
            'date_fin' => ['nullable', 'date'],
        ]);

        $terme = trim($data['q'] ?? '');

        $page = JournalAudit::with(['acteur:id,nom,prenom,type_utilisateur', 'user:id,nom,prenom,type_utilisateur'])
            ->when($data['action'] ?? null, fn ($q, $action) => $q->where('action', $action))
            ->when($data['role'] ?? null, fn ($q, $role) => $q->whereHas('acteur', fn ($u) => $u->where('type_utilisateur', $role)))
            ->when($data['date_debut'] ?? null, fn ($q, $d) => $q->where('date_heure', '>=', Carbon::parse($d)->startOfDay()))
            ->when($data['date_fin'] ?? null, fn ($q, $d) => $q->where('date_heure', '<=', Carbon::parse($d)->endOfDay()))
            ->when($terme !== '', function ($q) use ($terme) {
                $q->where(function ($q) use ($terme) {
                    $numero = ltrim($terme, '#nN°o ');
                    if ($numero !== '' && ctype_digit($numero)) {
                        $q->orWhere('commande_id', (int) $numero);
                    }
                    $q->orWhere('action', 'like', "%{$terme}%")
                        ->orWhere('details', 'like', "%{$terme}%")
                        ->orWhereHas('acteur', fn ($u) => $u->where('nom', 'like', "%{$terme}%")->orWhere('prenom', 'like', "%{$terme}%"));
                });
            })
            ->orderByDesc('date_heure')->orderByDesc('id')
            ->paginate(paginate_per_page($request))
            ->through(fn (JournalAudit $j) => [
                'id' => $j->id,
                'date' => $j->date_heure,
                'action' => $j->action,
                'entite' => $j->entite_concernee,
                'details' => $j->details,
                'commande_id' => $j->commande_id,
                'adresse_ip' => $j->adresse_ip,
                'acteur' => $j->acteur ? [
                    'id' => $j->acteur->id,
                    'nom' => trim(($j->acteur->prenom ?? '').' '.($j->acteur->nom ?? '')),
                    'role' => $j->acteur->type_utilisateur,
                ] : null,
                'concerne' => $j->user && $j->user_id !== $j->acteur_id ? [
                    'id' => $j->user->id,
                    'nom' => trim(($j->user->prenom ?? '').' '.($j->user->nom ?? '')),
                    'role' => $j->user->type_utilisateur,
                ] : null,
            ]);

        return $this->success([
            'actions' => JournalAudit::query()->distinct()->orderBy('action')->pluck('action'),
            'entrees' => $page,
        ]);
    }
}
