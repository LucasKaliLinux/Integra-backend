<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NoticiaRelevancia extends Model
{
    protected $table = 'noticia_relevancias';

    protected $fillable = [
        'tipo_match',
        'termo',
        'score',
        'status',
        'publicado_em',
    ];

    protected $casts = [
        'score' => 'integer',
        'publicado_em' => 'datetime',
    ];

    public function noticia(): BelongsTo
    {
        return $this->belongsTo(Noticia::class);
    }

    public function deputado(): BelongsTo
    {
        return $this->belongsTo(Deputado::class);
    }
}
