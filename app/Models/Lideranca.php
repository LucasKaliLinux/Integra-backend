<?php

namespace App\Models;

use App\Models\Concerns\MontaIndiceBusca;
use Illuminate\Database\Eloquent\Model;

class Lideranca extends Model
{
    use MontaIndiceBusca;

    protected $fillable = [
        'id_municipio',
        'deputado_id',      // ✅ Relacionamento principal
        'user_id',          // ⚠️ NOTA: Considera-se que é campo legado ou para audit
        'classificacao_id',
        'funcao_id',
        'nome',
        'telefone',
        'instagram',
        'data_nascimento',
        'observacao',
        'pontuacao',
        'nivel_atividade',
        'subnotas_json',
        'updated_engajamento_at',
    ];

    protected $casts = [
        'pontuacao' => 'float',
        'nivel_atividade' => 'integer',
        'subnotas_json' => 'json',
        'updated_engajamento_at' => 'datetime',
    ];

    protected $hidden = [
        'slug',
        // Caminho físico no disco privado nunca sai cru — a ficha recebe `foto_url`.
        'foto_path',
    ];

    public function scopeForDeputado($query, $deputadoId)
    {
        return $query->where('deputado_id', $deputadoId);
    }

    /**
     * Campos que compõem a coluna `busca` (ver MontaIndiceBusca). Nome em dobro
     * para pesar mais que telefone/observação/relações no ranking.
     *
     * @return array<int, string|null>
     */
    protected function camposParaBusca(): array
    {
        $this->loadMissing(['municipio', 'classificacao', 'funcao']);

        return [
            $this->nome,
            $this->nome,
            $this->telefone,
            $this->observacao,
            $this->municipio?->nome,
            $this->classificacao?->nome,
            $this->funcao?->nome,
        ];
    }

    public function scopeFilter($query, $filters)
    {
        return $query
            // Filtro por município
            ->when($filters['municipio'] ?? null, fn ($q, $v) => $q->where('id_municipio', $v)
            )

            // Filtro por cargo (função)
            ->when($filters['cargo'] ?? null, fn ($q, $v) => $q->where('funcao_id', $v)
            )

            // Filtro por classificação
            ->when($filters['classificacao'] ?? null, fn ($q, $v) => $q->where('classificacao_id', $v)
            )

            // Busca textual (nome ou telefone)
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where(fn ($subQ) => $subQ->where('nome', 'like', "%{$v}%")
                ->orWhere('telefone', 'like', "%{$v}%")
            )
            );
    }

    public function isPolitica(): bool
    {
        return $this->classificacao?->slug === 'politica';
    }

    /*
    |--------------------------------------------------------------------------
    | RELACIONAMENTOS
    |--------------------------------------------------------------------------
    */

    public function deputado()
    {
        return $this->belongsTo(Deputado::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function municipio()
    {
        return $this->belongsTo(Municipio::class, 'id_municipio', 'id_municipio');
    }

    public function classificacao()
    {
        return $this->belongsTo(ClassificacaoLideranca::class, 'classificacao_id');
    }

    public function funcao()
    {
        return $this->belongsTo(CargoLideranca::class, 'funcao_id');
    }

    /**
     * Vínculo eleitoral (só existe para lideranças políticas vindas do TSE).
     * A presença desta relação é o que distingue política de manual na ficha.
     */
    public function politica()
    {
        return $this->hasOne(LiderancaPolitica::class, 'lideranca_id');
    }

    /**
     * Ações em que esta liderança foi vinculada (demandas solicitadas por ela).
     * Inverso de Acao::liderancas(), pelo mesmo pivot acao_lideranca.
     */
    public function acoes()
    {
        return $this->belongsToMany(Acao::class, 'acao_lideranca');
    }

    public static function classificacaoEditavel($classificacaoId): bool
    {
        $classificacao = ClassificacaoLideranca::find($classificacaoId);

        if (! $classificacao) {
            return false;
        }

        // Lista de classificações que NÃO podem ser criadas/editadas manualmente
        $classificacoesProtegidas = ['politica']; // ⬅️ Fácil adicionar mais!

        return ! in_array($classificacao->slug, $classificacoesProtegidas);
    }

    public static function cargoPertenceAClassificacao($funcaoId, $classificacaoId): bool
    {
        return CargoLideranca::where('id', $funcaoId)
            ->where('classificacao_id', $classificacaoId)
            ->exists();
    }
}
