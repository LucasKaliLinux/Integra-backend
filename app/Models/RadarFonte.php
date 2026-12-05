<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RadarFonte extends Model
{
    /** Valores aceitos na coluna enum `abrangencia`. */
    public const ABRANGENCIAS = ['municipal', 'regional', 'estadual', 'nacional'];

    protected $table = 'radar_fontes';

    protected $fillable = [
        'nome',
        'url_site',
        'url_feed',
        'dominio',
        'categoria',
        'abrangencia',
        'ativo',
        'bloqueada',
    ];

    protected $casts = [
        'ativo' => 'boolean',
        'bloqueada' => 'boolean',
        'ultimo_sucesso_em' => 'datetime',
    ];

    public function noticias(): HasMany
    {
        return $this->hasMany(Noticia::class);
    }
}
