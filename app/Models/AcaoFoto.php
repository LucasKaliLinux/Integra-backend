<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class AcaoFoto extends Model
{
    protected $table = 'acao_fotos';

    /**
     * SOMENTE os campos seguros. `acao_id`, `deputado_id`, `foto_path` e
     * `created_by` são gravados EXPLICITAMENTE pelo controller — nunca por
     * mass assignment (evita IDOR/forjar tenant pelo body).
     */
    protected $fillable = [
        'legenda',
        'data',
        'ordem',
    ];

    protected $casts = [
        'data' => 'date',
        'ordem' => 'integer',
    ];

    protected static function booted(): void
    {
        // Espelha removerFoto() da liderança: ao deletar a linha VIA ELOQUENT,
        // remove o arquivo do disco PRIVADO. O delete da Ação apaga as fotos via
        // Eloquent (ver Acao::booted) justamente para disparar este evento — o
        // cascade de FK sozinho apagaria as linhas sem tocar nos arquivos.
        static::deleting(function (AcaoFoto $foto) {
            if ($foto->foto_path && Storage::disk('local')->exists($foto->foto_path)) {
                Storage::disk('local')->delete($foto->foto_path);
            }
        });
    }

    public function acao()
    {
        return $this->belongsTo(Acao::class, 'acao_id');
    }

    public function autor()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Participantes da foto (quem aparece). Cada um é um rótulo/snapshot,
     * opcionalmente vinculado a uma liderança do gabinete. O cascadeOnDelete da
     * FK apaga as linhas junto com a foto.
     */
    public function participantes()
    {
        return $this->hasMany(AcaoFotoParticipante::class, 'acao_foto_id');
    }
}
