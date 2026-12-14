<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeputadoTermoRadar extends Model
{
    protected $table = 'deputado_termos_radar';

    protected $fillable = [
        'termo',
        'tipo',
    ];

    public function deputado(): BelongsTo
    {
        return $this->belongsTo(Deputado::class);
    }
}
