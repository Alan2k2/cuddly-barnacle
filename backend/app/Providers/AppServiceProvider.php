<?php

namespace App\Providers;

use App\Services\CommercialPosting;
use App\Services\DocumentLinks;
use App\Services\GeneralLedger;
use App\Services\PosPosting;
use App\Services\StockPosting;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->tag([DocumentLinks::class, CommercialPosting::class, StockPosting::class, PosPosting::class, GeneralLedger::class], 'erp.posting');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
