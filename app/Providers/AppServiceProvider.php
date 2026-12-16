<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\PostgresConcurrencyErrorDetector;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ConcurrencyErrorDetector::class, PostgresConcurrencyErrorDetector::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
