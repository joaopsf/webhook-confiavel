<?php

namespace Database\Seeders;

use App\Models\Destino;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Cadastra o destino embutido. A URL sai do APP_URL, então ele precisa estar certo
     * (no cPanel, o endereço do subdomínio com https).
     */
    public function run(): void
    {
        Destino::query()->updateOrCreate(
            ['nome' => 'Destino de teste'],
            ['url' => rtrim(config()->string('app.url'), '/').'/destino-teste', 'fonte' => '*', 'ativo' => true],
        );
    }
}
