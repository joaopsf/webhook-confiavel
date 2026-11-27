<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fila pra hospedagem sem worker contínuo (cPanel): o cron roda schedule:run a cada
 * minuto e o agendador chama este comando.
 *
 * Ele roda `queue:work --stop-when-empty` e, quando a fila esvazia, olha se tem job com
 * delay vencendo antes do fim do minuto (um reenvio marcado pra daqui a 4s, por exemplo).
 * Se tem, espera e roda de novo. Se não tem, sai na hora e não ocupa processo à toa.
 * Sem isso, todo reenvio com espera menor que 1 minuto sairia só no minuto seguinte.
 */
class RodarFila extends Command
{
    protected $signature = 'fila:rodar {--segundos=55 : quanto tempo pode ficar no ar}';

    protected $description = 'Esvazia a fila e espera os reenvios que vencem dentro do minuto';

    public function handle(): int
    {
        $fim = time() + max(1, (int) $this->option('segundos'));

        while (time() < $fim) {
            $this->call('queue:work', [
                '--stop-when-empty' => true,
                '--max-time' => max(1, $fim - time()),
                '--tries' => 1,
                '--sleep' => 1,
            ]);

            $proximo = $this->proximoJob();
            if ($proximo === null || $proximo >= $fim) {
                break;
            }

            sleep(max(0, $proximo - time()));
        }

        return self::SUCCESS;
    }

    /** Quando o próximo job da fila fica disponível (unix), ou null se a fila está vazia. */
    private function proximoJob(): ?int
    {
        $valor = DB::table(config()->string('queue.connections.database.table', 'jobs'))
            ->whereNull('reserved_at')
            ->min('available_at');

        return is_numeric($valor) ? (int) $valor : null;
    }
}
