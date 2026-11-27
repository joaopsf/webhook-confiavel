<?php

namespace App\Providers;

use App\Webhooks\Backoff;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Backoff::class, fn (): Backoff => Backoff::daConfig());
    }

    public function boot(): void
    {
        // Pega cedo o N+1 e o atributo digitado errado, em vez de descobrir em produção.
        Model::shouldBeStrict(! $this->app->isProduction());
    }
}
