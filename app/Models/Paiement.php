<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Paiement extends Model
{
    use HasFactory;

    protected $fillable = [
        'referenceNumber',
        'amount',
        'description',
        'countryCurrencyCode',
        'customerEmail',
        'customerFirstName',
        'customerLastname',
        'customerPhoneNumber',
        'user_id',
        'forfait_id',
        'code_promo_id',
        'montant_initial',
        'montant_reduction',
        'montant_final',
        'statut',
        'fineopay_reference',
        'checkout_link',
        'date_debut',
        'date_fin',
        'reponse_api',
        // Véhicules supplémentaires
        'type', // 'forfait' (défaut) ou 'vehicule_supplementaire'
        'abonnement_usager_id',
        'nombre_vehicules_supplementaires',
        'montant_vehicules_supplementaires',
    ];

    public const TYPE_FORFAIT = 'forfait';
    public const TYPE_VEHICULE_SUPPLEMENTAIRE = 'vehicule_supplementaire';

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'date_debut' => 'datetime',
        'date_fin' => 'datetime',
        'montant_initial' => 'decimal:2',
        'montant_reduction' => 'decimal:2',
        'montant_final' => 'decimal:2',
        'reponse_api' => 'array',
        'nombre_vehicules_supplementaires' => 'integer',
        'montant_vehicules_supplementaires' => 'decimal:2',
    ];

    public function estVehiculeSupplementaire(): bool
    {
        return $this->type === self::TYPE_VEHICULE_SUPPLEMENTAIRE;
    }

    // Relation avec l'utilisateur
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Relation avec le forfait
    public function forfait()
    {
        return $this->belongsTo(Forfait::class);
    }
}
