<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Noticia extends Model
{
    protected $table = 'noticias';

    protected $fillable = [
        'titulo',
        'resumo',
        'url_canonica',
        'fonte_nome',
        'fonte_dominio',
        'imagem_url',
        'categoria',
        'publicado_em',
    ];

    protected $casts = [
        'publicado_em' => 'datetime',
        // Flag GLOBAL do artigo: setada no service (nunca via fill() de request).
        'eh_politica_regional' => 'boolean',
    ];

    public function fonte(): BelongsTo
    {
        return $this->belongsTo(RadarFonte::class, 'radar_fonte_id');
    }

    public function relevancias(): HasMany
    {
        return $this->hasMany(NoticiaRelevancia::class);
    }
}
