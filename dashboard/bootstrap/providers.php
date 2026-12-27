<?php

declare(strict_types=1);

use App\Providers\AlertsServiceProvider;
use App\Providers\ApiServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\BackupsServiceProvider;
use App\Providers\BroadcastingServiceProvider;
use App\Providers\CommandsServiceProvider;
use App\Providers\DockerfileGenerationServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\GitServiceProvider;
use App\Providers\HibernationServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\ImportsServiceProvider;
use App\Providers\InteractiveSessionsServiceProvider;
use App\Providers\PreviewsServiceProvider;
use App\Providers\RemoteAccessServiceProvider;
use App\Providers\SecurityServiceProvider;
use App\Providers\StorageServiceProvider;
use App\Providers\TemplatesServiceProvider;
use App\Providers\TransfersServiceProvider;
use App\Providers\TypeScriptTransformerServiceProvider;

return [
    AlertsServiceProvider::class,
    AppServiceProvider::class,
    ApiServiceProvider::class,
    BackupsServiceProvider::class,
    BroadcastingServiceProvider::class,
    CommandsServiceProvider::class,
    DockerfileGenerationServiceProvider::class,
    FortifyServiceProvider::class,
    GitServiceProvider::class,
    HibernationServiceProvider::class,
    HorizonServiceProvider::class,
    ImportsServiceProvider::class,
    InteractiveSessionsServiceProvider::class,
    PreviewsServiceProvider::class,
    RemoteAccessServiceProvider::class,
    SecurityServiceProvider::class,
    StorageServiceProvider::class,
    TemplatesServiceProvider::class,
    TransfersServiceProvider::class,
    TypeScriptTransformerServiceProvider::class,
];
