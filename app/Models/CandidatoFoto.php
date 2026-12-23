<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Foto GLOBAL de um candidato da base eleitoral do TSE.
 *
 * Chave natural (e PK composta) = `ano` + `sequencial_candidato`. Eloquent não
 * suporta PK composta nativamente, então as gravações em lote do import operam
 * via query builder (DB::table('candidato_fotos')->updateOrInsert(...)). Este
 * model existe para leitura pontual e tipagem.
 */
class CandidatoFoto extends Model
{
    protected $table = 'candidato_fotos';

    /** PK composta (ano, sequencial_candidato): sem auto-increment. */
    public $incrementing = false;

    protected $fillable = [
        'ano',
        'sequencial_candidato',
        'foto_path',
    ];

    protected $casts = [
        'ano' => 'integer',
        'sequencial_candidato' => 'integer',
    ];
}
