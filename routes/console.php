<?php

use App\Models\Evento;
use Illuminate\Support\Facades\Schedule;

// No cPanel o cron chama `schedule:run` a cada minuto; o resto sai daqui.

// withoutOverlapping: se o minuto anterior ainda está esperando um reenvio, não sobe outro worker.
Schedule::command('fila:rodar --segundos=55')->everyMinute()->withoutOverlapping(2);

Schedule::command('webhooks:destravar')->everyFiveMinutes();

Schedule::command('model:prune', ['--model' => [Evento::class]])->hourly();
