<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Auditoria APPEND-ONLY de reivindicações de titularidade de gabinete.
 */
class ClaimAuditoria extends Model
{
    protected $table = 'claim_auditorias';

    protected $fillable = [
        'user_id',
        'gabinete_id',
        'titulo_reivindicado',
        'plano',
        'ip',
        'user_agent',
        'gateway_transaction_id',
        'sinais',
        'decisao',
        'revisor_id',
        'decidido_em',
    ];

    protected $casts = [
        'sinais' => 'array',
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
}
