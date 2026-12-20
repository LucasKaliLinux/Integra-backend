<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Vínculo eleitoral de uma liderança política (espelho da candidatura do TSE).
 *
 * A chave natural que liga à base eleitoral do TSE é `sequencial_candidato` + `ano`
 * (= SQ_CANDIDATO). Os dados ricos (partido, nome de urna, votos) vivem em
 * `candidaturas`/`votacao` e são juntados sob demanda por EleicaoLiderancaService.
 */
class LiderancaPolitica extends Model
{
    protected $table = 'liderancas_politicas';

    protected $fillable = [
        'lideranca_id',
        'sequencial_candidato',
        'ano',
        'titulo_eleitoral',
        'resultado',
    ];

    public function lideranca()
    {
        return $this->belongsTo(Lideranca::class, 'lideranca_id');
    }
}
