<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Feed de atividade da equipe do gabinete (Sala de Situação).
 *
 * Append-only: só `created_at` (UPDATED_AT = null). Escrito pelos controllers
 * via FeedService::registrar(). Nunca por observer/job.
 */
class FeedAtividade extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'feed_atividades';

    protected $fillable = [
        'deputado_id',
        'user_id',
        'verbo',
        'alvo_tipo',
        'alvo_id',
        'alvo_rotulo',
        'contexto',
    ];

    protected $casts = [
        'contexto' => 'array',
    ];

    /**
     * Ator: usuário que realizou a ação. Pode ser null ("Usuário removido").
     */
    public function ator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function deputado(): BelongsTo
    {
        return $this->belongsTo(Deputado::class);
    }
}
