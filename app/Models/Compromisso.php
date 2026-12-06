<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Compromisso extends Model
{
    protected $table = 'compromissos';

    protected $fillable = [
        'deputado_id',
        'user_id',
        'titulo',
        'tipo',
        'data',
        'hora_inicio',
        'status',
        'id_municipio',
        'local',
        'responsavel_user_id',
        'responsavel_nome',
        'participantes',
        'observacao',
    ];

    protected $casts = [
        'data' => 'date',
        'participantes' => 'array',
    ];

    public function scopeForDeputado($query, $deputadoId)
    {
        return $query->where('deputado_id', $deputadoId);
    }

    public function scopeFilter($query, array $filters)
    {
        return $query
            // Janela de datas (calendário / lista) — inclusiva.
            ->when($filters['de'] ?? null, fn ($q, $v) => $q->whereDate('data', '>=', $v))
            ->when($filters['ate'] ?? null, fn ($q, $v) => $q->whereDate('data', '<=', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['municipio'] ?? null, fn ($q, $v) => $q->where('id_municipio', $v))
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where(fn ($sub) => $sub->where('titulo', 'like', "%{$v}%")
                ->orWhere('local', 'like', "%{$v}%")
                ->orWhere('responsavel_nome', 'like', "%{$v}%")
            ));
    }

    /*
    |--------------------------------------------------------------------------
    | RELACIONAMENTOS
    |--------------------------------------------------------------------------
    */

    public function deputado(): BelongsTo
    {
        return $this->belongsTo(Deputado::class);
    }

    public function municipio(): BelongsTo
    {
        return $this->belongsTo(Municipio::class, 'id_municipio', 'id_municipio');
    }

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_user_id');
    }

    public function criador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
