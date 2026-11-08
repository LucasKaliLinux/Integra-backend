<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aceite de termos — APPEND-ONLY. Não há fluxo de update/delete no app.
 */
class Aceite extends Model
{
    protected $table = 'aceites';

    protected $fillable = [
        'user_id',
        'termo_id',
        'aceito_em',
        'ip',
        'user_agent',
    ];

    protected $casts = [
        'aceito_em' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function termo(): BelongsTo
    {
        return $this->belongsTo(Termo::class);
    }
}
