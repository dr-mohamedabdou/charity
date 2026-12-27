<?php

namespace App\Domain\Documents;

use App\Domain\Documents\Console\CheckDocuments;
use App\Domain\Documents\Console\CleanUpDocuments;
use App\Domain\Documents\Console\EraseListedDocuments;
use App\Domain\Documents\Console\ScanDocuments;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class DocumentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Each attempt, also a refused one. DocumentService limits what an organization saves.
        RateLimiter::for('documents', fn (Request $request) => Limit::perMinute(30)->by("documents|{$request->user()->id}"));

        // Enough for work, and slow for taking everything along. Attempts up to the limit also leave a line in the history.
        RateLimiter::for('document-downloads', fn (Request $request) => Limit::perMinute(60)->by("document-downloads|{$request->user()->id}"));

        if ($this->app->runningInConsole()) {
            $this->commands([ScanDocuments::class, CleanUpDocuments::class, CheckDocuments::class, EraseListedDocuments::class]);
        }
    }
}
