<?php

namespace App\Console\Commands;

use App\Jobs\EntregarEvento;
use App\Models\Entrega;
use App\Webhooks\StatusEntrega;
use Illuminate\Console\Command;

/**
 * Rede de segurança. Se o worker morrer no meio de uma tentativa (deploy, limite de
 * memória do cPanel), a entrega fica "aguardando" sem nenhum job na fila.
 *
 * Aqui ela ganha um job novo. Se o job antigo ainda existir, não tem problema:
 * os dois têm o mesmo número de tentativa e só um passa pelo "pegar a vez".
 */
class DestravarEntregas extends Command
{
    protected $signature = 'webhooks:destravar {--minutos=10 : parada há mais que isso conta como travada}';

    protected $description = 'Repõe na fila as entregas aguardando que ficaram sem job';

    public function handle(): int
    {
        $limite = now()->subMinutes(max(1, (int) $this->option('minutos')));
        $total = 0;

        Entrega::query()
            ->where('status', StatusEntrega::Aguardando)
            ->where('updated_at', '<', $limite)
            ->where(fn ($q) => $q->whereNull('proxima_tentativa_em')->orWhere('proxima_tentativa_em', '<', $limite))
            ->each(function (Entrega $entrega) use (&$total): void {
                EntregarEvento::dispatch($entrega->id, $entrega->tentativas + 1);
                $total++;
            });

        $this->info("{$total} entrega(s) de volta na fila.");

        return self::SUCCESS;
    }
}
