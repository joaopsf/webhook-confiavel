<?php

namespace App\Models;

use App\Jobs\EntregarEvento;
use App\Webhooks\StatusEntrega;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Um evento indo pra um destino. Guarda o estado; o histórico fica em Tentativa.
 *
 * @property int $id
 * @property int $evento_id
 * @property int $destino_id
 * @property StatusEntrega $status
 * @property int $tentativas
 * @property int $tentativas_na_rodada
 * @property Carbon|null $proxima_tentativa_em
 * @property Carbon|null $entregue_em
 * @property string|null $motivo
 * @property Carbon $created_at
 * @property-read Evento $evento
 * @property-read Destino $destino
 */
class Entrega extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => StatusEntrega::class,
            'proxima_tentativa_em' => 'datetime',
            'entregue_em' => 'datetime',
        ];
    }

    /** @return BelongsTo<Evento, $this> */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class);
    }

    /** @return BelongsTo<Destino, $this> */
    public function destino(): BelongsTo
    {
        return $this->belongsTo(Destino::class);
    }

    /** @return HasMany<Tentativa, $this> */
    public function historico(): HasMany
    {
        return $this->hasMany(Tentativa::class)->orderBy('numero');
    }

    /**
     * Tira da fila de mortas e começa uma rodada nova de tentativas.
     *
     * O UPDATE só acha a linha se ela ainda estiver morta, então dois cliques (ou duas
     * abas) não criam duas rodadas. Devolve false quando não havia o que reenviar.
     */
    public function reenviar(): bool
    {
        $mudou = self::query()
            ->whereKey($this->id)
            ->where('status', StatusEntrega::Morta)
            ->update([
                'status' => StatusEntrega::Aguardando,
                'tentativas_na_rodada' => 0,
                'motivo' => null,
                'proxima_tentativa_em' => now(),
                'updated_at' => now(),
            ]) === 1;

        if ($mudou) {
            $this->refresh();
            EntregarEvento::dispatch($this->id, $this->tentativas + 1);
        }

        return $mudou;
    }
}
