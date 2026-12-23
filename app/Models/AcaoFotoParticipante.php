<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Participante de uma foto da seção "Trabalho" (quem aparece na foto).
 *
 * Pode estar vinculado a uma liderança do gabinete (`lideranca_id`) ou ser um
 * participante "desconhecido pelo sistema" (`lideranca_id = null`). `nome` é
 * sempre o rótulo/snapshot exibido.
 */
class AcaoFotoParticipante extends Model
{
    protected $table = 'acao_foto_participantes';

    /**
     * `acao_foto_id` e `deputado_id` são gravados EXPLICITAMENTE pelo controller
     * (derivados da foto/tenant) — nunca por mass assignment, evitando forjar
     * tenant pelo body. `lideranca_id` já passou pela validação IDOR (Rule::exists
     * escopado por deputado_id) no FormRequest.
     */
    protected $fillable = [
        'nome',
        'lideranca_id',
    ];

    protected $casts = [
        'lideranca_id' => 'integer',
    ];

    public function foto()
    {
        return $this->belongsTo(AcaoFoto::class, 'acao_foto_id');
    }

    public function lideranca()
    {
        return $this->belongsTo(Lideranca::class, 'lideranca_id');
    }
}
