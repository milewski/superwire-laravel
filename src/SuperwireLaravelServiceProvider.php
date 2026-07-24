<?php

declare(strict_types = 1);

namespace Superwire\Laravel;

use Illuminate\Support\ServiceProvider;
use Superwire\Laravel\Runtime\ExecutorRuntimeLimits;
use Superwire\Laravel\Runtime\RemoteWorkflowExecutor;

final class SuperwireLaravelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/superwire.php', 'superwire');

        $this->app->singleton(RemoteWorkflowExecutor::class, function (): RemoteWorkflowExecutor {

            return new RemoteWorkflowExecutor(
                baseUrl: (string) config('superwire.executor.url'),
                timeout: (int) config('superwire.executor.timeout', 300),
                limits: new ExecutorRuntimeLimits(
                    maximumSseLineBytes: (int) config(
                        'superwire.executor.limits.maximum_sse_line_bytes',
                        ExecutorRuntimeLimits::DEFAULT_MAXIMUM_SSE_LINE_BYTES,
                    ),
                    maximumSseFrameBytes: (int) config(
                        'superwire.executor.limits.maximum_sse_frame_bytes',
                        ExecutorRuntimeLimits::DEFAULT_MAXIMUM_SSE_FRAME_BYTES,
                    ),
                    maximumSseDataBytes: (int) config(
                        'superwire.executor.limits.maximum_sse_data_bytes',
                        ExecutorRuntimeLimits::DEFAULT_MAXIMUM_SSE_DATA_BYTES,
                    ),
                    maximumHistoryEvents: (int) config(
                        'superwire.executor.limits.maximum_history_events',
                        ExecutorRuntimeLimits::DEFAULT_MAXIMUM_HISTORY_EVENTS,
                    ),
                    maximumHistoryBytes: (int) config(
                        'superwire.executor.limits.maximum_history_bytes',
                        ExecutorRuntimeLimits::DEFAULT_MAXIMUM_HISTORY_BYTES,
                    ),
                ),
            );

        });
    }

    public function boot(): void
    {
        $this->publishes(
            paths: [ __DIR__ . '/../config/superwire.php' => config_path('superwire.php') ],
            groups: 'superwire-config',
        );
    }
}
