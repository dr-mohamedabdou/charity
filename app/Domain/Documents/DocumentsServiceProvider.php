<?php

namespace App\Domain\Documents;

use App\Domain\Documents\Console\CleanUpDocuments;
use App\Domain\Documents\Console\ScanDocuments;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class DocumentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // So that neither a person nor an organization can fill the disk or the scanner's queue.
        RateLimiter::for('documents', fn (Request $request) => [
            Limit::perMinute(30)->by("documents|{$request->user()->id}"),
            Limit::perHour(600)->by("documents-tenant|{$request->user()->tenant_id}"),
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([ScanDocuments::class, CleanUpDocuments::class]);
        }
    }
}
