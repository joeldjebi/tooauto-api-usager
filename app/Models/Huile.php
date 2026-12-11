<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Référentiel des huiles moteur (USR-06).
 * kilometrage = nombre de km avant la prochaine vidange avec cette huile.
 */
class Huile extends Model
{
    protected $table = 'huiles';

    protected $fillable = [
        'libelle',
        'kilometrage',
        'statut',
    ];

    protected $casts = [
        'kilometrage' => 'integer',
        'statut' => 'integer',
    ];
}
