<?php

use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\OperationReleased;
use Laravel\Octane\Events\RequestHandled;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\TickReceived;
use Laravel\Octane\Events\TickTerminated;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\Events\WorkerStarting;
use Laravel\Octane\Events\WorkerStopping;
use Laravel\Octane\Listeners\CloseMonologHandlers;
use Laravel\Octane\Listeners\EnsureUploadedFilesAreValid;
use Laravel\Octane\Listeners\EnsureUploadedFilesCanBeMoved;
use Laravel\Octane\Listeners\FlushOnce;
use Laravel\Octane\Listeners\FlushTemporaryContainerInstances;
use Laravel\Octane\Listeners\ReportException;
use Laravel\Octane\Listeners\StopWorkerIfNecessary;
use Laravel\Octane\Octane;

return [
    'server' => env('OCTANE_SERVER', 'roadrunner'),
    'https' => env('OCTANE_HTTPS', false),

    // Keep the request, task and worker lifecycle in sync with laravel/octane.
    'listeners' => [
        WorkerStarting::class => [
            EnsureUploadedFilesAreValid::class,
            EnsureUploadedFilesCanBeMoved::class,
        ],
        RequestReceived::class => [
            ...Octane::prepareApplicationForNextOperation(),
            ...Octane::prepareApplicationForNextRequest(),
        ],
        RequestHandled::class => [],
        RequestTerminated::class => [],
        TaskReceived::class => [...Octane::prepareApplicationForNextOperation()],
        TaskTerminated::class => [],
        TickReceived::class => [...Octane::prepareApplicationForNextOperation()],
        TickTerminated::class => [],
        OperationTerminated::class => [
            FlushOnce::class,
            FlushTemporaryContainerInstances::class,
        ],
        OperationReleased::class => [],
        WorkerErrorOccurred::class => [
            ReportException::class,
            StopWorkerIfNecessary::class,
        ],
        WorkerStopping::class => [CloseMonologHandlers::class],
    ],
    'warm' => [...Octane::defaultServicesToWarm()],
    'flush' => [],
    'tables' => [
        'example:1000' => ['name' => 'string:1000', 'votes' => 'int'],
    ],
    'cache' => ['rows' => 1000, 'bytes' => 10000],
    'watch' => [
        'app', 'bootstrap', 'config/**/*.php', 'database/**/*.php', 'public/**/*.php',
        'resources/**/*.php', 'routes', 'composer.lock', '.env',
    ],
    'garbage' => 50,
    // StartRoadRunnerCommand passes this value to http.pool.supervisor.exec_ttl.
    'max_execution_time' => (int) env('OCTANE_MAX_EXECUTION_TIME', 120),
    'state_file' => env('OCTANE_STATE_FILE', storage_path('logs/octane-server-state.json')),
    'roadrunner' => [
        'command' => env('OCTANE_ROADRUNNER_COMMAND', 'vendor/bin/roadrunner-worker'),
        'http_middleware' => env('OCTANE_ROADRUNNER_HTTP_MIDDLEWARE', 'static'),
    ],
];
