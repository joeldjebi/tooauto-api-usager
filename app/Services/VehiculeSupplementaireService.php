<?php

namespace App\Services;

use App\Models\AbonnementUsager;
use App\Models\Forfait_usager;
use App\Models\Paiement;
use App\Models\Vehicule;
use App\Models\VehiculeSupplementaire;
use Carbon\Carbon;
use RuntimeException;

/**
 * Véhicules supplémentaires : au-delà du nombre de véhicules inclus dans son forfait,
 * l'usager achète un véhicule en plus, au prorata du temps restant sur son abonnement.
 *
 * Règles :
 * - prix de base = prix du forfait après réduction (sans code promo) ;
 * - prorata = prix de base × jours restants ÷ durée de l'abonnement en jours ;
 * - arrondi à la centaine supérieure, 500 FCFA minimum ;
 * - valable jusqu'à la fin de l'abonnement en cours ;
 * - sans forfait actif (ou forfait gratuit) : pas d'achat possible ;
 * - au renouvellement, les véhicules supplémentaires encore utilisés sont inclus
 *   automatiquement, au prix plein du nouveau forfait.
 */
class VehiculeSupplementaireService
{
    public const MONTANT_MINIMUM = 500;
    public const ARRONDI = 100;

    public function __construct(private CodePromoService $codePromoService)
    {
    }

    /**
     * Dernier abonnement actif et non expiré de l'usager (même règle que la limite de véhicules).
     */
    public function abonnementActif(int $userId): ?AbonnementUsager
    {
        $abonnement = AbonnementUsager::where('user_id', $userId)
            ->where('statut', 1)
            ->with('forfait')
            ->latest()
            ->first();

        if (!$abonnement || !$abonnement->forfait) {
            return null;
        }

        if ($abonnement->date_fin && $abonnement->date_fin->isPast()) {
            return null;
        }

        return $abonnement;
    }

    public function nombreActifs(AbonnementUsager $abonnement): int
    {
        return VehiculeSupplementaire::where('abonnement_usager_id', $abonnement->id)
            ->where('statut', 1)
            ->count();
    }

    /**
     * Prix plein d'un véhicule supplémentaire pour ce forfait : prix après réduction du forfait.
     */
    public function prixUnitaire(Forfait_usager $forfait, int $userId): float
    {
        $quote = $this->codePromoService->quote(null, $forfait, $userId);

        return round((float) $quote['montant_apres_reduction_forfait'], 2);
    }

    /**
     * Prix au prorata d'un véhicule supplémentaire sur l'abonnement en cours.
     *
     * @throws RuntimeException si l'achat n'est pas possible (message affichable à l'usager)
     */
    public function devis(int $userId): array
    {
        $abonnement = $this->abonnementActif($userId);

        if (!$abonnement) {
            throw new RuntimeException("Vous devez d'abord souscrire à un forfait pour ajouter un véhicule supplémentaire.");
        }

        $forfait = $abonnement->forfait;
        $prixUnitaire = $this->prixUnitaire($forfait, $userId);

        if ($prixUnitaire <= 0) {
            throw new RuntimeException("Votre forfait ne permet pas d'ajouter un véhicule supplémentaire. Passez à un forfait payant.");
        }

        $aujourdhui = Carbon::today();
        $dateDebut = $abonnement->date_debut->copy()->startOfDay();
        $dateFin = $abonnement->date_fin->copy()->startOfDay();

        $joursTotal = max(1, $dateDebut->diffInDays($dateFin));
        $joursRestants = (int) $aujourdhui->diffInDays($dateFin, false);

        if ($joursRestants <= 0) {
            throw new RuntimeException("Votre abonnement se termine aujourd'hui. Renouvelez-le pour ajouter un véhicule.");
        }

        $joursRestants = min($joursRestants, $joursTotal);
        $montantBrut = $prixUnitaire * $joursRestants / $joursTotal;
        $montant = (int) (ceil($montantBrut / self::ARRONDI) * self::ARRONDI);
        $montant = max(self::MONTANT_MINIMUM, $montant);

        return [
            'abonnement' => $abonnement,
            'forfait' => $forfait,
            'prix_unitaire' => $prixUnitaire,
            'jours_total' => $joursTotal,
            'jours_restants' => $joursRestants,
            'montant' => $montant,
            'date_fin' => $abonnement->date_fin->toDateString(),
        ];
    }

    /**
     * Limite de véhicules de l'usager : véhicules du forfait + véhicules supplémentaires actifs.
     */
    public function quota(int $userId): array
    {
        $abonnement = $this->abonnementActif($userId);
        $utilise = Vehicule::where('user_id', $userId)->count();

        if (!$abonnement) {
            return [
                'abonnement' => null,
                'inclus_forfait' => 0,
                'supplementaires' => 0,
                'maximum' => 0,
                'utilise' => $utilise,
                'restant' => 0,
            ];
        }

        $inclus = (int) ($abonnement->forfait->nombre_vehicule ?? 0);
        $supplementaires = $this->nombreActifs($abonnement);
        $maximum = $inclus + $supplementaires;

        return [
            'abonnement' => $abonnement,
            'inclus_forfait' => $inclus,
            'supplementaires' => $supplementaires,
            'maximum' => $maximum,
            'utilise' => $utilise,
            'restant' => max(0, $maximum - $utilise),
        ];
    }

    /**
     * Après paiement d'un véhicule supplémentaire : crée le droit (une seule fois par paiement).
     */
    public function activer(Paiement $paiement): VehiculeSupplementaire
    {
        $existant = VehiculeSupplementaire::where('paiement_id', $paiement->id)->first();

        if ($existant) {
            return $existant;
        }

        $abonnement = AbonnementUsager::findOrFail($paiement->abonnement_usager_id);

        return VehiculeSupplementaire::create([
            'user_id' => $paiement->user_id,
            'abonnement_usager_id' => $abonnement->id,
            'paiement_id' => $paiement->id,
            'montant' => $paiement->amount,
            'date_debut' => now(),
            'date_fin' => $abonnement->date_fin,
            'statut' => 1,
        ]);
    }

    /**
     * Renouvellement : nombre de véhicules supplémentaires à inclure dans le prix du nouveau forfait.
     * On reprend ceux du dernier abonnement, mais seulement s'ils sont encore nécessaires
     * (véhicules enregistrés au-delà de ce que le nouveau forfait inclut).
     */
    public function nombreAInclure(int $userId, Forfait_usager $nouveauForfait): int
    {
        $dernierAbonnement = AbonnementUsager::where('user_id', $userId)
            ->where('statut', 1)
            ->latest()
            ->first();

        if (!$dernierAbonnement) {
            return 0;
        }

        $supplementaires = $this->nombreActifs($dernierAbonnement);

        if ($supplementaires === 0) {
            return 0;
        }

        $vehicules = Vehicule::where('user_id', $userId)->count();
        $auDela = max(0, $vehicules - (int) $nouveauForfait->nombre_vehicule);

        return min($supplementaires, $auDela);
    }

    /**
     * Renouvellement payé : rattache les véhicules supplémentaires inclus au nouvel abonnement
     * (une seule fois par paiement).
     */
    public function rattacher(Paiement $paiement, AbonnementUsager $abonnement): int
    {
        $nombre = (int) ($paiement->nombre_vehicules_supplementaires ?? 0);

        if ($nombre <= 0 || VehiculeSupplementaire::where('paiement_id', $paiement->id)->exists()) {
            return 0;
        }

        $montantUnitaire = round((float) $paiement->montant_vehicules_supplementaires / $nombre, 2);

        for ($i = 0; $i < $nombre; $i++) {
            VehiculeSupplementaire::create([
                'user_id' => $abonnement->user_id,
                'abonnement_usager_id' => $abonnement->id,
                'paiement_id' => $paiement->id,
                'montant' => $montantUnitaire,
                'date_debut' => $abonnement->date_debut,
                'date_fin' => $abonnement->date_fin,
                'statut' => 1,
            ]);
        }

        return $nombre;
    }
}
