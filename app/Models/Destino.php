<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $nome
 * @property string $url
 * @property string $fonte
 * @property bool $ativo
 */
class Destino extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['ativo' => 'boolean'];
    }

    /** @return HasMany<Entrega, $this> */
    public function entregas(): HasMany
    {
        return $this->hasMany(Entrega::class);
    }

    /**
     * Destinos ativos que assinam a fonte.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDaFonte(Builder $query, string $fonte): void
    {
        $query->where('ativo', true)->whereIn('fonte', [$fonte, '*']);
    }
}
