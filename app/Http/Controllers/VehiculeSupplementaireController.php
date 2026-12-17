<?php

namespace App\Http\Controllers;

use App\Models\Paiement;
use App\Services\FineoPayService;
use App\Services\VehiculeSupplementaireService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Achat d'un véhicule supplémentaire au-delà de ceux inclus dans le forfait,
 * au prorata du temps restant sur l'abonnement.
 * Le paiement passe par FineoPay ; il est confirmé par le callback FineoPay existant.
 */
class VehiculeSupplementaireController extends Controller
{
    public function __construct(
        private VehiculeSupplementaireService $vehiculeSupplementaireService,
        private FineoPayService $fineoPayService
    ) {
    }

    /**
     * GET /vehicule-supplementaire/devis : prix du prochain véhicule et état de la limite.
     */
    public function devis(Request $request): JsonResponse
    {
        $user = $request->user();
        $quota = $this->vehiculeSupplementaireService->quota((int) $user->id);

        try {
            $devis = $this->vehiculeSupplementaireService->devis((int) $user->id);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'quota' => $this->formatQuota($quota),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Prix du véhicule supplémentaire.',
            'data' => $this->formatDevis($devis),
            'quota' => $this->formatQuota($quota),
        ]);
    }

    /**
     * POST /vehicule-supplementaire/acheter : crée le paiement et renvoie le lien FineoPay.
     */
    public function acheter(Request $request): JsonResponse
    {
        $request->validate([
            'customerFirstName' => 'required|string',
            'customerLastname' => 'required|string',
            'customerPhoneNumber' => 'required|string',
            'customerEmail' => 'nullable|email',
            'countryCurrencyCode' => 'nullable|string',
        ]);

        $user = $request->user();

        try {
            $devis = $this->vehiculeSupplementaireService->devis((int) $user->id);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $abonnement = $devis['abonnement'];
        $montant = $devis['montant'];
        $reference = 'TOO-VS-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(6));

        $paiement = Paiement::create([
            'referenceNumber' => $reference,
            'amount' => $montant,
            'description' => 'Véhicule supplémentaire - forfait ' . $devis['forfait']->libelle,
            'countryCurrencyCode' => $request->countryCurrencyCode,
            'customerEmail' => $request->customerEmail,
            'customerFirstName' => $request->customerFirstName,
            'customerLastname' => $request->customerLastname,
            'customerPhoneNumber' => $request->customerPhoneNumber,
            'user_id' => $user->id,
            'forfait_id' => $abonnement->forfait_id,
            'montant_initial' => $montant,
            'montant_reduction' => 0,
            'montant_final' => $montant,
            'statut' => 'en_attente',
            'type' => Paiement::TYPE_VEHICULE_SUPPLEMENTAIRE,
            'abonnement_usager_id' => $abonnement->id,
        ]);

        $checkoutPayload = [
            'title' => 'Véhicule supplémentaire TOO AUTO',
            'amount' => $montant,
            'callbackUrl' => $this->fineoPayService->callbackUrl(),
            'syncRef' => $reference,
            'inputs' => [],
        ];

        try {
            $fineoPayResponse = $this->fineoPayService->createCheckoutLink($checkoutPayload);
        } catch (\Throwable $e) {
            $paiement->forceFill([
                'statut' => 'failed',
                'reponse_api' => ['provider' => 'fineopay', 'error' => $e->getMessage()],
            ])->save();

            Log::error('Véhicule supplémentaire : appel FineoPay en échec.', [
                'syncRef' => $reference,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la génération du lien de paiement.',
            ], 502);
        }

        $checkoutLink = data_get($fineoPayResponse, 'body.data.checkoutLink');

        if (!$checkoutLink) {
            $paiement->forceFill([
                'statut' => 'failed',
                'reponse_api' => ['provider' => 'fineopay', 'response' => $fineoPayResponse],
            ])->save();

            return response()->json([
                'success' => false,
                'message' => 'FineoPay n’a pas retourné de lien de paiement.',
            ], 502);
        }

        $paiement->forceFill([
            'checkout_link' => $checkoutLink,
            'reponse_api' => ['provider' => 'fineopay', 'checkout' => $fineoPayResponse],
        ])->save();

        return response()->json([
            'success' => true,
            'message' => 'Lien de paiement généré avec succès.',
            'data' => [
                'paiement' => $paiement,
                'checkoutLink' => $checkoutLink,
                'syncRef' => $reference,
                'devis' => $this->formatDevis($devis),
            ],
        ], 201);
    }

    private function formatDevis(array $devis): array
    {
        return [
            'montant' => $devis['montant'],
            'prix_vehicule_forfait' => $devis['prix_unitaire'],
            'jours_restants' => $devis['jours_restants'],
            'jours_total' => $devis['jours_total'],
            'valable_jusqu_au' => $devis['date_fin'],
            'forfait' => [
                'id' => $devis['forfait']->id,
                'libelle' => $devis['forfait']->libelle,
            ],
        ];
    }

    private function formatQuota(array $quota): array
    {
        return [
            'inclus_forfait' => $quota['inclus_forfait'],
            'supplementaires' => $quota['supplementaires'],
            'maximum' => $quota['maximum'],
            'utilise' => $quota['utilise'],
            'restant' => $quota['restant'],
        ];
    }
}
