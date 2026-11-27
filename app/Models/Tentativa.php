<?php

namespace App\Models;

use App\Webhooks\Resultado;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $entrega_id
 * @property int $numero
 * @property Resultado $resultado
 * @property int|null $status_http
 * @property int $duracao_ms
 * @property string|null $erro
 * @property string|null $trecho_resposta
 * @property int|null $espera_segundos
 * @property Carbon $feita_em
 */
class Tentativa extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'resultado' => Resultado::class,
            'feita_em' => 'datetime',
        ];
    }

    /** @return BelongsTo<Entrega, $this> */
    public function entrega(): BelongsTo
    {
        return $this->belongsTo(Entrega::class);
    }
}
