<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Droit à un véhicule en plus de ceux inclus dans le forfait.
 * Valable du paiement jusqu'à la fin de l'abonnement auquel il est rattaché.
 */
class VehiculeSupplementaire extends Model
{
    protected $table = 'vehicules_supplementaires';

    protected $fillable = [
        'user_id',
        'abonnement_usager_id',
        'paiement_id',
        'montant',
        'date_debut',
        'date_fin',
        'statut',
    ];

    protected $casts = [
        'montant' => 'decimal:2',
        'date_debut' => 'date',
        'date_fin' => 'date',
        'statut' => 'integer',
    ];

    public function abonnementUsager()
    {
        return $this->belongsTo(AbonnementUsager::class, 'abonnement_usager_id');
    }

    public function paiement()
    {
        return $this->belongsTo(Paiement::class, 'paiement_id');
    }
}
