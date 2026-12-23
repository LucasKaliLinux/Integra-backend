<?php

namespace App\Models;

use App\Models\Concerns\MontaIndiceBusca;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Compromisso extends Model
{
    use MontaIndiceBusca;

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
        'orgao_governo_id',
        'responsavel_user_id', // ⚠️ DEPRECATED: usar `participantes` para responsabilidade
        'responsavel_nome',
        'participantes',
        'observacao',
    ];

    /**
     * ⚠️ DEPRECATION NOTICE
     *
     * `responsavel_user_id` foi substituído por `participantes` (array de nomes livres).
     * O campo `responsavel_user_id` é mantido por backward compatibility; novos
     * compromissos devem usar `participantes` para registrar responsabilidade.
     * Dados antigos não serão migrados. Função `responsavel()` abaixo segue consultando
     * este campo legado.
     */
    protected $casts = [
        'data' => 'date',
        'participantes' => 'array',
    ];

    public function scopeForDeputado($query, $deputadoId)
    {
        return $query->where('deputado_id', $deputadoId);
    }

    /**
     * Campos que compõem a coluna `busca` (ver MontaIndiceBusca). Título em
     * dobro para pesar mais que tipo/local/observação no ranking.
     *
     * @return array<int, string|null>
     */
    protected function camposParaBusca(): array
    {
        $this->loadMissing(['municipio', 'orgao']);

        return [
            $this->titulo,
            $this->titulo,
            $this->tipo,
            $this->local,
            $this->orgao?->nome,
            $this->responsavel_nome,
            $this->observacao,
            $this->municipio?->nome,
        ];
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

    /**
     * Local do compromisso quando for um órgão de governo selecionado (base
     * GLOBAL `orgaos_governo`). Alternativa à coluna `local` em texto livre.
     */
    public function orgao(): BelongsTo
    {
        return $this->belongsTo(OrgaoGoverno::class, 'orgao_governo_id');
    }

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_user_id');
    }

    public function criador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Ações vinculadas ao compromisso (base do briefing / drawer).
     * O escopo por deputado é garantido na validação ao vincular.
     */
    public function acoes(): BelongsToMany
    {
        return $this->belongsToMany(Acao::class, 'compromisso_acao')
            ->withTimestamps();
    }
}
