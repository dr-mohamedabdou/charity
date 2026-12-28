<?php

use App\Domain\Documents\DocumentsServiceProvider;
use App\Domain\Identity\IdentityServiceProvider;
use App\Domain\Tenancy\TenancyServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    TenancyServiceProvider::class,
    IdentityServiceProvider::class,
    DocumentsServiceProvider::class,
];
