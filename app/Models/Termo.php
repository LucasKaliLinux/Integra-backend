<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Termo extends Model
{
    protected $table = 'termos';

    protected $fillable = [
        'versao',
        'conteudo',
        'arquivo_url',
        'publicado_em',
        'vigente',
    ];

    protected $casts = [
        'vigente' => 'boolean',
        'publicado_em' => 'datetime',
    ];

    public function aceites(): HasMany
    {
        return $this->hasMany(Aceite::class);
    }

    /**
     * Termo atualmente vigente (o mais recente marcado como vigente).
     */
    public static function vigente(): ?self
    {
        return static::where('vigente', true)->latest('publicado_em')->first();
    }
}
