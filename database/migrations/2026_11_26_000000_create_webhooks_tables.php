<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('eventos', function (Blueprint $table) {
            $table->id();
            $table->string('fonte', 40);
            // Id que a fonte deu ao evento. É a chave de idempotência.
            $table->string('id_externo', 100);
            $table->string('tipo', 100)->nullable();
            // Corpo exatamente como chegou, byte a byte. É ele que a assinatura cobre.
            $table->longText('payload');
            $table->json('cabecalhos');
            $table->timestamp('recebido_em');

            // O banco garante a idempotência, não o código: dois pedidos ao mesmo tempo não passam juntos.
            $table->unique(['fonte', 'id_externo']);
            $table->index('recebido_em');
        });

        Schema::create('destinos', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 80);
            $table->string('url', 500);
            // '*' recebe de todas as fontes.
            $table->string('fonte', 40)->default('*');
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::create('entregas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evento_id')->constrained('eventos')->cascadeOnDelete();
            $table->foreignId('destino_id')->constrained('destinos')->cascadeOnDelete();
            // aguardando | entregue | morta
            $table->string('status', 20)->default('aguardando');
            $table->unsignedInteger('tentativas')->default(0);
            // Zera quando alguém manda reenviar da fila de mortas; o limite vale por rodada.
            $table->unsignedInteger('tentativas_na_rodada')->default(0);
            $table->timestamp('proxima_tentativa_em')->nullable();
            $table->timestamp('entregue_em')->nullable();
            $table->string('motivo', 200)->nullable();
            $table->timestamps();

            $table->unique(['evento_id', 'destino_id']);
            $table->index('status');
        });

        Schema::create('tentativas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entrega_id')->constrained('entregas')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            // sucesso | temporaria | definitiva
            $table->string('resultado', 20);
            $table->unsignedSmallInteger('status_http')->nullable();
            $table->unsignedInteger('duracao_ms');
            $table->string('erro', 200)->nullable();
            $table->text('trecho_resposta')->nullable();
            // Espera escolhida pra próxima tentativa, quando houve uma.
            $table->unsignedInteger('espera_segundos')->nullable();
            $table->timestamp('feita_em');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tentativas');
        Schema::dropIfExists('entregas');
        Schema::dropIfExists('destinos');
        Schema::dropIfExists('eventos');
    }
};
