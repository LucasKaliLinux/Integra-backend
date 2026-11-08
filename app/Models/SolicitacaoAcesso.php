<?php

namespace App\Models;

use App\Enums\SolicitacaoAcessoStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SolicitacaoAcesso extends Model
{
    protected $table = 'solicitacoes_acesso';

    /**
     * `status` e `decidido_por` são setados server-side pela decisão do admin.
     * `nome`/`email` guardam o solicitante PÚBLICO (sem conta); `user_id` fica
     * nulo até a aprovação gerar a conta.
     */
    protected $fillable = [
        'user_id',
        'gabinete_id',
        'nome',
        'email',
        'mensagem',
    ];

    protected $casts = [
        'status' => SolicitacaoAcessoStatus::class,
        'decidido_em' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function gabinete(): BelongsTo
    {
        return $this->belongsTo(Gabinete::class);
    }

    public function decididoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por');
    }
}
