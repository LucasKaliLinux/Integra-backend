<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Deputado extends Model
{
    use HasFactory;

    protected $fillable = [
        'titulo_eleitoral',
        'nome',
        'nome_urna',
        'partido',
        'cargo',
        'ativo',
    ];

    protected $casts = [
        'ativo' => 'boolean',
    ];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Gabinete (tenant/conta) — relação 1:1 com o deputado.
     */
    public function gabinete(): HasOne
    {
        return $this->hasOne(Gabinete::class);
    }

    public function acoes(): HasMany
    {
        return $this->hasMany(Acao::class);
    }

    public function liderancas(): HasMany
    {
        return $this->hasMany(Lideranca::class);
    }

    public function imports()
    {
        return $this->hasMany(Import::class);
    }

    public function exports()
    {
        return $this->hasMany(Export::class);
    }

    public function municipios(): BelongsToMany
    {
        return $this->belongsToMany(
            Municipio::class,
            'user_municipios',
            'deputado_id',
            'id_municipio'
        )->withPivot('user_id');
    }

    public function termosRadar(): HasMany
    {
        return $this->hasMany(DeputadoTermoRadar::class);
    }

    public function atividadeLogs(): HasMany
    {
        return $this->hasMany(AtividadeLog::class);
    }

    public function atividadeSessoes(): HasMany
    {
        return $this->hasMany(AtividadeSessao::class);
    }
}
