<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReuniaoLideranca extends Model
{
    protected $fillable = [
        'deputado_id',
        'lideranca_id',
        'compromisso_id',
        'data',
        'tipo',
        'resultado',
        'observacao',
    ];

    protected $casts = [
        'data' => 'date',
    ];

    /*
    |--------------------------------------------------------------------------
    | RELACIONAMENTOS
    |--------------------------------------------------------------------------
    */

    public function deputado()
    {
        return $this->belongsTo(Deputado::class);
    }

    public function lideranca()
    {
        return $this->belongsTo(Lideranca::class);
    }

    public function compromisso()
    {
        return $this->belongsTo(Compromisso::class);
    }

    /*
    |--------------------------------------------------------------------------
    | SCOPES
    |--------------------------------------------------------------------------
    */

    /**
     * Escopo: apenas reuniões do deputado informado.
     */
    public function scopeForDeputado($query, $deputadoId)
    {
        return $query->where('deputado_id', $deputadoId);
    }

    /**
     * Escopo: apenas reuniões dos últimos N dias.
     */
    public function scopeUltimas($query, int $dias = 60)
    {
        return $query->where('data', '>=', now()->subDays($dias)->toDateString());
    }
}
