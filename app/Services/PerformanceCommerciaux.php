<?php

namespace App\Services;

use App\Models\Commande;
use App\Models\Commercial;
use App\Models\Parametre;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Performance des commerciaux (tableau « Performance & classements » de
 * l'Admin) : métriques par commercial sur une période, score composite,
 * classement, objectifs (mensuels, proratisés à la période), comparaison avec
 * la période précédente et séries temporelles.
 *
 * Une « vente » = une commande acquise (validée, en préparation, en
 * livraison ou livrée — STATUTS_COMMISSION_COMMERCIAL_ACQUISE), datée par
 * date_commande. Le chiffre d'affaires est le montant_total de ces commandes.
 */
class PerformanceCommerciaux
{
    public const PERIODES = ['semaine', 'mois', 'mois_dernier', '30j', 'trimestre', 'annee', 'tout'];

    public const CLE_OBJECTIFS = 'objectifs_commerciaux';

    /** Objectif de la période = objectif mensuel × ce multiplicateur. */
    private const MULTIPLICATEUR_OBJECTIF = [
        'semaine' => 7 / 30.44,
        'mois' => 1,
        'mois_dernier' => 1,
        '30j' => 1,
        'trimestre' => 3,
        'annee' => 12,
    ];

    /** Objectifs mensuels par défaut, par catégorie (modifiables par l'Admin). */
    public static function objectifsParDefaut(): array
    {
        $defaut = [
            CATEGORIE_COMMERCIAL_INTERNE => ['ventes' => 20, 'ca' => 0],
            CATEGORIE_COMMERCIAL_INDEPENDANT => ['ventes' => 10, 'ca' => 0],
        ];
        $enregistre = json_decode((string) Parametre::lire(self::CLE_OBJECTIFS), true);

        if (! is_array($enregistre)) {
            return $defaut;
        }

        foreach ($defaut as $categorie => $valeurs) {
            $defaut[$categorie] = [
                'ventes' => (int) ($enregistre[$categorie]['ventes'] ?? $valeurs['ventes']),
                'ca' => (float) ($enregistre[$categorie]['ca'] ?? $valeurs['ca']),
            ];
        }

        return $defaut;
    }

    /**
     * Bornes de la période et de la période précédente de même durée.
     *
     * @return array{debut: ?CarbonImmutable, fin: CarbonImmutable, precedent: ?array{0: CarbonImmutable, 1: CarbonImmutable}}
     */
    public static function bornes(string $periode): array
    {
        $maintenant = CarbonImmutable::now();

        [$debut, $fin] = match ($periode) {
            'semaine' => [$maintenant->startOfWeek(), $maintenant->endOfWeek()],
            'mois_dernier' => [$maintenant->subMonthNoOverflow()->startOfMonth(), $maintenant->subMonthNoOverflow()->endOfMonth()],
            '30j' => [$maintenant->subDays(29)->startOfDay(), $maintenant->endOfDay()],
            'trimestre' => [$maintenant->subMonthsNoOverflow(2)->startOfMonth(), $maintenant->endOfMonth()],
            'annee' => [$maintenant->startOfYear(), $maintenant->endOfYear()],
            'tout' => [null, $maintenant->endOfDay()],
            default => [$maintenant->startOfMonth(), $maintenant->endOfMonth()],
        };

        $precedent = null;
        if ($debut) {
            $duree = $debut->diffInSeconds($fin);
            $precedent = [$debut->subSeconds((int) $duree + 1), $debut->subSecond()];
        }

        return ['debut' => $debut, 'fin' => $fin, 'precedent' => $precedent];
    }

    public function calculer(string $periode, ?string $categorie = null): array
    {
        $periode = in_array($periode, self::PERIODES, true) ? $periode : 'mois';
        ['debut' => $debut, 'fin' => $fin, 'precedent' => $precedent] = self::bornes($periode);
        $maintenant = CarbonImmutable::now();

        $commerciaux = Commercial::with('user:id,nom,prenom,telephone,photo,statut_compte,created_at,derniere_activite')
            ->where('type_commercial', TYPE_COMMERCIAL_HUMAIN)
            ->when($categorie && in_array($categorie, CATEGORIES_COMMERCIAL, true), fn ($q) => $q->where('categorie_commercial', $categorie))
            ->get()
            ->filter(fn (Commercial $c) => $c->user && $c->user->statut_compte !== STATUT_COMPTE_SUPPRIME)
            ->values();
        $ids = $commerciaux->pluck('user_id');

        // Début réel des données (« tout ») pour les séries et la proratisation.
        $premiere = Commande::whereIn('commercial_id', $ids)->min('date_commande');
        $debutEffectif = $debut ?? ($premiere ? CarbonImmutable::parse($premiere)->startOfDay() : $maintenant->startOfMonth());
        $finEffective = $fin->greaterThan($maintenant) ? $maintenant : $fin;

        $commandes = Commande::whereIn('commercial_id', $ids)
            ->whereBetween('date_commande', [$debutEffectif, $fin])
            ->with(['lignes.produit', 'commercial'])
            ->get();

        $precedentes = $precedent
            ? Commande::whereIn('commercial_id', $ids)->whereBetween('date_commande', $precedent)
                ->whereIn('statut_commande', STATUTS_COMMISSION_COMMERCIAL_ACQUISE)
                ->get(['id', 'commercial_id', 'montant_total'])
                ->groupBy('commercial_id')
            : collect();

        // Clients dont la toute première commande (tous commerciaux confondus) tombe dans la période.
        $premieresParClient = Commande::whereIn('client_id', $commandes->pluck('client_id')->unique())
            ->selectRaw('client_id, MIN(date_commande) as premiere')->groupBy('client_id')
            ->pluck('premiere', 'client_id');

        $derniereActivite = Commande::whereIn('commercial_id', $ids)
            ->selectRaw('commercial_id, MAX(date_commande) as derniere')->groupBy('commercial_id')
            ->pluck('derniere', 'commercial_id');

        $seaux = $this->seaux($debutEffectif, $fin);
        $objectifsDefaut = self::objectifsParDefaut();
        $joursPeriode = max(1, (int) floor($debutEffectif->diffInDays($fin)) + 1);
        $fractionEcoulee = $fin->lessThanOrEqualTo($maintenant)
            ? 1.0
            : max(0.0, min(1.0, ($debutEffectif->diffInSeconds($maintenant)) / max(1, $debutEffectif->diffInSeconds($fin))));
        $avecObjectifs = $periode !== 'tout';

        $parCommercial = $commandes->groupBy('commercial_id');
        $multiplicateur = self::MULTIPLICATEUR_OBJECTIF[$periode] ?? 1;
        $lignes = $commerciaux->map(function (Commercial $c) use ($parCommercial, $precedentes, $premieresParClient, $derniereActivite, $seaux, $objectifsDefaut, $multiplicateur, $fractionEcoulee, $avecObjectifs, $debutEffectif, $fin) {
            /** @var Collection<int, Commande> $toutes */
            $toutes = $parCommercial->get($c->user_id, collect());
            $acquises = $toutes->filter(fn (Commande $cmd) => in_array($cmd->statut_commande, STATUTS_COMMISSION_COMMERCIAL_ACQUISE, true));
            $livrees = $toutes->where('statut_commande', STATUT_COMMANDE_LIVREE);
            $annulees = $toutes->where('statut_commande', STATUT_COMMANDE_ANNULEE);
            $enAttente = $toutes->filter(fn (Commande $cmd) => ! in_array($cmd->statut_commande, [...STATUTS_COMMISSION_COMMERCIAL_ACQUISE, STATUT_COMMANDE_ANNULEE], true));

            $ventes = $acquises->count();
            $ca = round((float) $acquises->sum('montant_total'), 2);
            $envoyees = $toutes->count();
            $precedentesC = $precedentes->get($c->user_id, collect());
            $caPrecedent = round((float) $precedentesC->sum('montant_total'), 2);

            $clients = $acquises->pluck('client_id')->unique();
            $nouveauxClients = $clients->filter(function ($clientId) use ($premieresParClient, $debutEffectif, $fin) {
                $premiere = $premieresParClient[$clientId] ?? null;

                return $premiere && CarbonImmutable::parse($premiere)->betweenIncluded($debutEffectif, $fin);
            })->count();

            $objVentesMensuel = $c->objectif_ventes_mensuel ?? $objectifsDefaut[$c->categorie_commercial]['ventes'] ?? 0;
            $objCaMensuel = (float) ($c->objectif_ca_mensuel ?? $objectifsDefaut[$c->categorie_commercial]['ca'] ?? 0);
            $prorata = $multiplicateur;
            $objVentes = $avecObjectifs && $objVentesMensuel > 0 ? max(1, (int) round($objVentesMensuel * $prorata)) : null;
            $objCa = $avecObjectifs && $objCaMensuel > 0 ? round($objCaMensuel * $prorata, 2) : null;

            $progressions = array_values(array_filter([
                $objVentes ? $ventes / $objVentes : null,
                $objCa ? $ca / $objCa : null,
            ], fn ($v) => $v !== null));
            $progression = $progressions ? array_sum($progressions) / count($progressions) : null;

            return [
                'user_id' => $c->user_id,
                'nom' => $c->user->nom,
                'prenom' => $c->user->prenom,
                'telephone' => $c->user->telephone,
                'photo' => $c->user->photo,
                'statut_compte' => $c->user->statut_compte,
                'en_ligne' => $c->user->estEnLigne(),
                'categorie_commercial' => $c->categorie_commercial,
                'commandes_envoyees' => $envoyees,
                'ventes' => $ventes,
                'livrees' => $livrees->count(),
                'annulees' => $annulees->count(),
                'en_attente' => $enAttente->count(),
                'chiffre_affaires' => $ca,
                'panier_moyen' => $ventes ? round($ca / $ventes, 2) : 0,
                'taux_conversion' => $envoyees ? round($ventes / $envoyees, 4) : 0,
                'taux_annulation' => $envoyees ? round($annulees->count() / $envoyees, 4) : 0,
                'taux_livraison' => $ventes ? round($livrees->count() / $ventes, 4) : 0,
                'produits_vendus' => (int) $acquises->sum(fn (Commande $cmd) => $cmd->lignes->sum('quantite')),
                'clients_servis' => $clients->count(),
                'nouveaux_clients' => $nouveauxClients,
                'commission' => round($acquises->sum(fn (Commande $cmd) => CommissionCommercial::montant($cmd, $c)), 2),
                'jours_actifs' => $toutes->map(fn (Commande $cmd) => $cmd->date_commande->toDateString())->unique()->count(),
                'derniere_activite' => $derniereActivite[$c->user_id] ?? null,
                'ventes_precedentes' => $precedentesC->count(),
                'ca_precedent' => $caPrecedent,
                'evolution_ca' => $caPrecedent > 0 ? round(($ca - $caPrecedent) / $caPrecedent, 4) : null,
                'objectif' => [
                    'ventes' => $objVentes,
                    'ca' => $objCa,
                    'ventes_mensuel' => $objVentesMensuel ?: null,
                    'ca_mensuel' => $objCaMensuel ?: null,
                    'personnalise' => $c->objectif_ventes_mensuel !== null || $c->objectif_ca_mensuel !== null,
                    'progression' => $progression !== null ? round($progression, 4) : null,
                    'attendu_a_date' => round($fractionEcoulee, 4),
                ],
                'tendance' => $this->serie($acquises, $seaux, fn (Collection $lot) => $lot->count()),
            ];
        });

        // Score composite 0–100 : CA 40 %, ventes 25 %, conversion 20 %, fiabilité (1 − annulation) 15 %,
        // CA et ventes rapportés au meilleur de l'équipe sur la période.
        $maxCa = max(1, (float) $lignes->max('chiffre_affaires'));
        $maxVentes = max(1, (int) $lignes->max('ventes'));
        $lignes = $lignes->map(function (array $l) use ($maxCa, $maxVentes) {
            $l['score'] = $l['commandes_envoyees'] === 0 ? 0 : (int) round(
                40 * ($l['chiffre_affaires'] / $maxCa)
                + 25 * ($l['ventes'] / $maxVentes)
                + 20 * $l['taux_conversion']
                + 15 * (1 - $l['taux_annulation'])
            );
            $l['statut_performance'] = $this->statut($l);

            return $l;
        })->sortBy([['score', 'desc'], ['chiffre_affaires', 'desc'], ['ventes', 'desc']])->values()
            ->map(fn (array $l, int $i) => $l + ['rang' => $i + 1]);

        $actifs = $lignes->where('commandes_envoyees', '>', 0);
        $ventesEquipe = (int) $lignes->sum('ventes');
        $envoyeesEquipe = (int) $lignes->sum('commandes_envoyees');
        $caEquipe = round((float) $lignes->sum('chiffre_affaires'), 2);
        $caPrecedentEquipe = round((float) $lignes->sum('ca_precedent'), 2);
        $avecObjectif = $lignes->filter(fn ($l) => $l['objectif']['progression'] !== null);

        $acquisesEquipe = $commandes->filter(fn (Commande $cmd) => in_array($cmd->statut_commande, STATUTS_COMMISSION_COMMERCIAL_ACQUISE, true));

        return [
            'periode' => [
                'cle' => $periode,
                'debut' => $debutEffectif->toDateString(),
                'fin' => $fin->toDateString(),
                'precedent' => $precedent ? [$precedent[0]->toDateString(), $precedent[1]->toDateString()] : null,
                'jours' => $joursPeriode,
                'fraction_ecoulee' => round($fractionEcoulee, 4),
                'avec_objectifs' => $avecObjectifs,
            ],
            'equipe' => [
                'commerciaux' => $lignes->count(),
                'actifs' => $actifs->count(),
                'inactifs' => $lignes->count() - $actifs->count(),
                'ventes' => $ventesEquipe,
                'commandes_envoyees' => $envoyeesEquipe,
                'chiffre_affaires' => $caEquipe,
                'ca_precedent' => $caPrecedentEquipe,
                'evolution_ca' => $caPrecedentEquipe > 0 ? round(($caEquipe - $caPrecedentEquipe) / $caPrecedentEquipe, 4) : null,
                'ventes_precedentes' => (int) $lignes->sum('ventes_precedentes'),
                'panier_moyen' => $ventesEquipe ? round($caEquipe / $ventesEquipe, 2) : 0,
                'taux_conversion' => $envoyeesEquipe ? round($ventesEquipe / $envoyeesEquipe, 4) : 0,
                'taux_annulation' => $envoyeesEquipe ? round($lignes->sum('annulees') / $envoyeesEquipe, 4) : 0,
                'commission' => round((float) $lignes->sum('commission'), 2),
                'nouveaux_clients' => (int) $lignes->sum('nouveaux_clients'),
                'produits_vendus' => (int) $lignes->sum('produits_vendus'),
                'objectifs_atteints' => $avecObjectif->filter(fn ($l) => $l['objectif']['progression'] >= 1)->count(),
                'avec_objectif' => $avecObjectif->count(),
                'score_moyen' => $actifs->count() ? (int) round($actifs->avg('score')) : 0,
            ],
            'series' => [
                'granularite' => $seaux['granularite'],
                'ca' => $this->serie($acquisesEquipe, $seaux, fn (Collection $lot) => round((float) $lot->sum('montant_total'), 2)),
                'ventes' => $this->serie($acquisesEquipe, $seaux, fn (Collection $lot) => $lot->count()),
            ],
            'objectifs_defaut' => $objectifsDefaut,
            'classement' => $lignes->values(),
        ];
    }

    /** Niveau de performance : par rapport à l'objectif s'il existe, sinon au score. */
    private function statut(array $l): string
    {
        if ($l['commandes_envoyees'] === 0) {
            return 'inactif';
        }

        $progression = $l['objectif']['progression'];
        if ($progression !== null) {
            $attendu = max(0.0001, $l['objectif']['attendu_a_date']);

            return match (true) {
                $progression >= 1 => 'objectif_atteint',
                $progression >= $attendu * 0.9 => 'en_bonne_voie',
                $progression >= $attendu * 0.5 => 'a_surveiller',
                default => 'sous_performance',
            };
        }

        return match (true) {
            $l['score'] >= 70 => 'performant',
            $l['score'] >= 40 => 'a_surveiller',
            default => 'sous_performance',
        };
    }

    /**
     * Découpage de la période en tranches : jour (≤ 31 j), semaine (≤ 6 mois), sinon mois.
     *
     * @return array{granularite: string, tranches: array<int, array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}>}
     */
    private function seaux(CarbonImmutable $debut, CarbonImmutable $fin): array
    {
        $jours = (int) floor($debut->diffInDays($fin)) + 1;
        $granularite = $jours <= 31 ? 'jour' : ($jours <= 186 ? 'semaine' : 'mois');
        $tranches = [];
        $curseur = match ($granularite) {
            'jour' => $debut->startOfDay(),
            'semaine' => $debut->startOfWeek(),
            default => $debut->startOfMonth(),
        };

        while ($curseur->lessThanOrEqualTo($fin) && count($tranches) < 60) {
            $finTranche = match ($granularite) {
                'jour' => $curseur->endOfDay(),
                'semaine' => $curseur->endOfWeek(),
                default => $curseur->endOfMonth(),
            };
            $libelle = match ($granularite) {
                'jour' => $curseur->format('d/m'),
                'semaine' => $curseur->format('d/m'),
                default => $curseur->locale('fr')->isoFormat('MMM YY'),
            };
            $tranches[] = [$curseur, $finTranche, $libelle];
            $curseur = match ($granularite) {
                'jour' => $curseur->addDay(),
                'semaine' => $curseur->addWeek(),
                default => $curseur->addMonthNoOverflow(),
            };
        }

        return ['granularite' => $granularite, 'tranches' => $tranches];
    }

    /** @return array<int, array{label: string, valeur: float|int}> */
    private function serie(Collection $commandes, array $seaux, callable $mesure): array
    {
        return array_map(function (array $tranche) use ($commandes, $mesure) {
            [$debut, $fin, $libelle] = $tranche;
            $lot = $commandes->filter(fn (Commande $cmd) => $cmd->date_commande->betweenIncluded($debut, $fin));

            return ['label' => $libelle, 'valeur' => $mesure($lot)];
        }, $seaux['tranches']);
    }
}
