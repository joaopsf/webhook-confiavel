<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $fonte
 * @property string $id_externo
 * @property string|null $tipo
 * @property string $payload
 * @property array<string, string> $cabecalhos
 * @property Carbon $recebido_em
 */
class Evento extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'cabecalhos' => 'array',
            'recebido_em' => 'datetime',
        ];
    }

    /** @return HasMany<Entrega, $this> */
    public function entregas(): HasMany
    {
        return $this->hasMany(Entrega::class);
    }

    /**
     * O painel é público, então o banco não pode crescer pra sempre.
     * Entregas e tentativas vão junto pela chave estrangeira com cascade.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('recebido_em', '<', now()->subHours(config()->integer('webhooks.guardar_por_horas')));
    }
}
