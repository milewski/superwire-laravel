<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum ExecutorDiagnosticCode: string
{
    case InvalidWorkflow = 'invalid_workflow';
    case InvalidInput = 'invalid_input';
    case InvalidSecrets = 'invalid_secrets';
    case InvalidOutput = 'invalid_output';
    case InvalidConfiguration = 'invalid_configuration';
    case ModelProviderFailed = 'model_provider_failed';
    case ModelRejected = 'model_rejected';
    case ProviderRateLimited = 'provider_rate_limited';
    case ProviderRetriesExhausted = 'provider_retries_exhausted';
    case ToolFailed = 'tool_failed';
    case McpFailed = 'mcp_failed';
    case CacheUnavailable = 'cache_unavailable';
    case StreamGap = 'stream_gap';
    case StreamExpired = 'stream_expired';
    case StreamCapacityExceeded = 'stream_capacity_exceeded';
    case UnknownRun = 'unknown_run';
    case CancellationConflict = 'cancellation_conflict';
    case EventTooLarge = 'event_too_large';
    case Cancelled = 'cancelled';
    case InternalPanic = 'internal_panic';
    case InternalError = 'internal_error';
}
