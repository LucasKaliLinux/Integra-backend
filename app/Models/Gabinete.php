<?php

namespace App\Models;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Gabinete extends Model
{
    protected $table = 'gabinetes';

    /**
     * `status`, `plano`, `revisao_interna` e `suspensao` NÃO são
     * mass-assignable a partir de request público — são derivados
     * server-side / pela máquina de estados. Mantemos fora do $fillable e
     * setamos explicitamente.
     */
    protected $fillable = [
        'deputado_id',
        'trial_ends_at',
        'gateway_customer_id',
        'gateway_subscription_id',
    ];

    protected $casts = [
        'status' => GabineteStatus::class,
        'plano' => GabinetePlano::class,
        'revisao_interna' => RevisaoInterna::class,
        'trial_ends_at' => 'datetime',
        'trial_concedido_em' => 'datetime',
        'assinatura_pendente_em' => 'datetime',
        'aprovado_em' => 'datetime',
    ];

    /**
     * "Cobrança gerada" = existe assinatura no gateway. A fonte da verdade é o
     * gateway_subscription_id — NÃO há estado novo para isso. Use este accessor
     * e o scope abaixo em vez de espalhar whereNotNull('gateway_subscription_id').
     */
    public function cobrancaGerada(): bool
    {
        return $this->gateway_subscription_id !== null;
    }

    public function scopeComCobrancaGerada($query)
    {
        return $query->whereNotNull('gateway_subscription_id');
    }

    public function scopeSemCobrancaGerada($query)
    {
        return $query->whereNull('gateway_subscription_id');
    }

    /**
     * Trial EXPIRADO em tempo real: o gabinete ainda está com status `trial`,
     * mas `trial_ends_at` já passou. O enforcement trata isso como bloqueado
     * IMEDIATAMENTE, sem depender do command `trials:expirar`/cron para
     * materializar o status.
     */
    public function trialExpirado(): bool
    {
        return $this->status === GabineteStatus::Trial
            && $this->trial_ends_at !== null
            && $this->trial_ends_at->isPast();
    }

    /**
     * Dias inteiros restantes até o fim do trial, arredondando p/ CIMA (9d12h →
     * 10) e nunca negativo (mínimo 0). `null` quando o gabinete não está em
     * trial (plano != trial OU sem `trial_ends_at`). Alimenta a TrialStrip.
     */
    public function trialDiasRestantes(): ?int
    {
        if ($this->plano !== GabinetePlano::Trial || $this->trial_ends_at === null) {
            return null;
        }

        $segundos = now()->diffInSeconds($this->trial_ends_at, false);

        return max(0, (int) ceil($segundos / 86400));
    }

    /**
     * Trial ainda disponível? Trial é one-shot por gabinete: `true` só enquanto
     * o gabinete NUNCA teve trial concedido (trial_concedido_em nulo). Depois de
     * usado, mais tempo grátis só via plano cortesia manual.
     */
    public function trialDisponivel(): bool
    {
        return $this->trial_concedido_em === null;
    }

    /**
     * Bloqueia TODAS as rotas de cliente (inclusive lookups, /users e
     * /notificacoes), independentemente do plano — inclui cortesia. Único
     * ponto de verdade (usado por EnsureIsClient): qualquer suspensão
     * (admin/billing/fraude) ou status Cancelado derruba o acesso.
     *
     * Antes vivia como `GabineteStatus::bloqueiaCliente()`, mas o enum sozinho
     * não tem acesso a `suspensao` (agora um overlay ortogonal ao status) —
     * por isso migrou para cá.
     */
    public function bloqueiaCliente(): bool
    {
        return $this->suspensao !== null || $this->status === GabineteStatus::Cancelado;
    }

    public function deputado(): BelongsTo
    {
        return $this->belongsTo(Deputado::class);
    }

    public function aprovadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprovado_por');
    }

    public function solicitacoes(): HasMany
    {
        return $this->hasMany(SolicitacaoAcesso::class);
    }

    public function claimAuditorias(): HasMany
    {
        return $this->hasMany(ClaimAuditoria::class);
    }

    /**
     * Usuários do gabinete (via deputado). Usado para revogar tokens em massa.
     */
    public function usuarios(): HasMany
    {
        return $this->hasMany(User::class, 'deputado_id', 'deputado_id');
    }
}
