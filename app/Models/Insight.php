<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Insight extends Model
{
    /**
     * Campos de controle (subject_*, deputado_id) NÃO entram em $fillable —
     * são atribuídos explicitamente pelo service, nunca vindos de request.
     *
     * @var list<string>
     */
    protected $fillable = [
        'escopo',
        'hash_dossie',
        'observacao_usuario',
        'payload',
        'confiabilidade',
        'modelo',
        'versao_prompt',
        'tokens_in',
        'tokens_out',
        'custo_usd',
        'generated_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'tokens_in' => 'integer',
        'tokens_out' => 'integer',
        'custo_usd' => 'decimal:6',
        'generated_at' => 'datetime',
    ];

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function deputado(): BelongsTo
    {
        return $this->belongsTo(Deputado::class);
    }
}
