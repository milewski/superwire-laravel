<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use Superwire\Laravel\Data\ExecutorDiagnostic;
use Superwire\Laravel\Enums\CacheOperation;
use Superwire\Laravel\Enums\DiagnosticSeverity;
use Superwire\Laravel\Enums\ExecutorDiagnosticSubjectKind;
use Superwire\Laravel\Enums\ExecutorStage;
use Superwire\Laravel\Runtime\ExecutorProtocolException;
use Superwire\Laravel\Enums\ExecutorEventKind;
use Superwire\Laravel\Runtime\ExecutorEvent;
use Superwire\Laravel\Runtime\ExecutorRuntimeLimits;
use Superwire\Laravel\Enums\DiagnosticRetryability;
use Superwire\Laravel\Enums\ExecutorDiagnosticCode;
use Superwire\Laravel\Enums\EventValueKind;
use Superwire\Laravel\Enums\McpImportKind;
use Superwire\Laravel\Enums\McpOperation;
use Superwire\Laravel\Tests\TestCase;
use UnexpectedValueException;

final class ExecutorEventTest extends TestCase
{
    private const int TIMESTAMP_MS = 1_750_000_000_000;

    public function test_it_keeps_all_executor_event_kinds_synchronized(): void
    {
        $eventKindValues = array_map(
            static fn (ExecutorEventKind $executorEventKind): string => $executorEventKind->value,
            ExecutorEventKind::cases(),
        );

        $this->assertSame([
            'workflow_started',
            'workflow_planned',
            'agent_loop_started',
            'agent_loop_completed',
            'agent_loop_failed',
            'agent_loop_cancelled',
            'context_compaction_started',
            'context_compaction_completed',
            'context_compaction_failed',
            'agent_file_created',
            'agent_file_deleted',
            'agent_started',
            'agent_completed',
            'agent_failed',
            'agent_cancelled',
            'tool_call_started',
            'tool_call_failed',
            'tool_call_completed',
            'mcp_tool_schema_fetch_started',
            'mcp_tool_schema_fetch_failed',
            'mcp_tool_schema_fetch_completed',
            'mcp_tool_validation_started',
            'mcp_tool_validation_failed',
            'mcp_tool_validation_completed',
            'mcp_call_started',
            'mcp_call_failed',
            'mcp_call_completed',
            'provider_attempt_started',
            'provider_attempt_completed',
            'provider_attempt_failed',
            'cache_degraded',
            'stream_gap',
            'workflow_completed',
            'workflow_failed',
            'workflow_cancelled',
        ], $eventKindValues);
    }

    #[DataProvider('canonicalEventProvider')]
    public function test_it_round_trips_canonical_executor_events_without_data_loss(array $payload): void
    {
        $event = ExecutorEvent::fromArray($payload);

        $this->assertSame(
            self::normalizeJsonValue($payload),
            self::normalizeJsonValue($event->toArray()),
        );
    }

    public static function canonicalEventProvider(): iterable
    {
        yield 'workflow started' => [ self::payload(ExecutorEventKind::WorkflowStarted) ];
        yield 'workflow planned' => [ self::payload(ExecutorEventKind::WorkflowPlanned, [
            'agent_execution_order' => [ 'researcher', 'writer' ],
            'mcp_imports' => [
                [
                    'name' => 'readme',
                    'kind' => 'resource',
                    'server_name' => 'filesystem',
                    'item_name' => 'README.md',
                ],
            ],
            'steps' => [ [ 'type' => 'agent', 'name' => 'researcher' ] ],
        ]) ];
        yield 'agent loop started' => [ self::payload(
            ExecutorEventKind::AgentLoopStarted,
            [
                'iteration_count' => 1,
                'binding_names' => [ 'item' ],
            ],
            'writer',
        ) ];
        yield 'agent loop completed with zero duration' => [ self::payload(
            ExecutorEventKind::AgentLoopCompleted,
            [ 'result_kind' => 'array', 'item_count' => 1, 'duration_ms' => 0, 'iteration_count' => 1 ],
            'writer',
        ) ];
        yield 'agent loop failed' => [ self::payload(
            ExecutorEventKind::AgentLoopFailed,
            [ 'duration_ms' => 5, 'iteration_index' => 0 ],
            'writer',
            'Loop failed',
        ) ];
        yield 'agent loop cancelled' => [ self::payload(
            ExecutorEventKind::AgentLoopCancelled,
            [ 'duration_ms' => 5, 'iteration_index' => 0 ],
            'writer',
            'Loop cancelled',
        ) ];
        yield 'context compaction started' => [ self::payload(
            ExecutorEventKind::ContextCompactionStarted,
            [ 'model' => 'fast', 'source_agent_name' => 'researcher' ],
            'writer',
        ) ];
        yield 'context compaction completed with zero duration' => [ self::payload(
            ExecutorEventKind::ContextCompactionCompleted,
            [ 'result_kind' => 'string', 'duration_ms' => 0 ],
            'writer',
        ) ];
        yield 'context compaction failed with zero duration' => [ self::payload(
            ExecutorEventKind::ContextCompactionFailed,
            [ 'duration_ms' => 0 ],
            'writer',
            'Compaction failed',
        ) ];
        yield 'agent file created with zero bytes' => [ self::payload(
            ExecutorEventKind::AgentFileCreated,
            [ 'filename' => 'report.txt', 'purpose' => 'analysis', 'bytes' => 0 ],
            'writer',
        ) ];
        yield 'agent file deleted' => [ self::payload(
            ExecutorEventKind::AgentFileDeleted,
            [ 'filename' => 'report.txt', 'purpose' => 'analysis' ],
            'writer',
        ) ];
        yield 'agent started with empty tools and zero iteration' => [ self::payload(
            ExecutorEventKind::AgentStarted,
            [ 'model' => 'fast', 'tools' => [], 'iteration_index' => 0 ],
            'writer',
        ) ];
        yield 'agent completed with zero and false fields' => [ self::payload(
            ExecutorEventKind::AgentCompleted,
            [ 'result_kind' => 'null', 'duration_ms' => 0, 'cache_hit' => false, 'iteration_index' => 0 ],
            'writer',
        ) ];
        yield 'agent failed' => [ self::payload(
            ExecutorEventKind::AgentFailed,
            [ 'duration_ms' => 5, 'iteration_index' => 0 ],
            'writer',
            'Agent failed',
        ) ];
        yield 'agent cancelled' => [ self::payload(
            ExecutorEventKind::AgentCancelled,
            [ 'duration_ms' => 5, 'iteration_index' => 0 ],
            'writer',
            'Agent cancelled',
        ) ];
        yield 'tool call started with no arguments' => [ self::payload(
            ExecutorEventKind::ToolCallStarted,
            [ 'tool_name' => 'search', 'argument_names' => [] ],
            'writer',
        ) ];
        yield 'tool call failed with zero duration' => [ self::payload(
            ExecutorEventKind::ToolCallFailed,
            [ 'tool_name' => 'search', 'duration_ms' => 0 ],
            'writer',
        ) ];
        yield 'tool call completed with zero duration' => [ self::payload(
            ExecutorEventKind::ToolCallCompleted,
            [ 'tool_name' => 'search', 'result_kind' => 'null', 'duration_ms' => 0 ],
            'writer',
        ) ];
        yield 'MCP schema fetch started' => [ self::payload(
            ExecutorEventKind::McpToolSchemaFetchStarted,
            [ 'server_name' => 'filesystem' ],
        ) ];
        yield 'MCP schema fetch failed' => [ self::payload(
            ExecutorEventKind::McpToolSchemaFetchFailed,
            [ 'server_name' => 'filesystem', 'duration_ms' => 0 ],
        ) ];
        yield 'MCP schema fetch completed' => [ self::payload(
            ExecutorEventKind::McpToolSchemaFetchCompleted,
            [ 'server_name' => 'filesystem', 'tool_count' => 0, 'duration_ms' => 0 ],
        ) ];
        yield 'MCP validation started with argument names' => [ self::payload(
            ExecutorEventKind::McpToolValidationStarted,
            [
                'tool_name' => 'search',
                'argument_names' => [ 'query' ],
            ],
            'writer',
        ) ];
        yield 'MCP validation failed' => [ self::payload(
            ExecutorEventKind::McpToolValidationFailed,
            [ 'tool_name' => 'search', 'duration_ms' => 0 ],
            'writer',
        ) ];
        yield 'MCP validation completed' => [ self::payload(
            ExecutorEventKind::McpToolValidationCompleted,
            [ 'tool_name' => 'search', 'duration_ms' => 0 ],
            'writer',
        ) ];
        yield 'MCP call started without arguments' => [ self::payload(ExecutorEventKind::McpCallStarted, [
            'operation' => 'read',
            'target_name' => 'readme',
            'server_name' => 'filesystem',
            'item_name' => 'README.md',
            'argument_names' => [],
        ]) ];
        yield 'MCP call failed with argument names' => [ self::payload(ExecutorEventKind::McpCallFailed, [
            'operation' => 'read',
            'target_name' => 'readme',
            'server_name' => 'filesystem',
            'item_name' => 'README.md',
            'argument_names' => [ 'path' ],
            'duration_ms' => 0,
        ]) ];
        yield 'MCP call completed with result metadata' => [ self::payload(ExecutorEventKind::McpCallCompleted, [
            'operation' => 'read',
            'target_name' => 'readme',
            'server_name' => 'filesystem',
            'item_name' => 'README.md',
            'argument_names' => [ 'path' ],
            'result_kind' => 'object',
            'item_count' => 1,
            'duration_ms' => 0,
        ]) ];
        yield 'provider attempt started' => [ self::payload(
            ExecutorEventKind::ProviderAttemptStarted,
            [ 'provider_name' => 'openai', 'model_name' => 'gpt-test', 'attempt' => 1, 'total_attempts' => 2 ],
            'writer',
        ) ];
        yield 'provider attempt completed' => [ self::payload(
            ExecutorEventKind::ProviderAttemptCompleted,
            [
                'provider_name' => 'openai',
                'model_name' => 'gpt-test',
                'attempt' => 1,
                'total_attempts' => 2,
                'duration_ms' => 7,
            ],
            'writer',
        ) ];
        yield 'provider attempt failed' => [ self::payload(
            ExecutorEventKind::ProviderAttemptFailed,
            [ 'provider_name' => 'openai', 'model_name' => 'gpt-test', 'attempt' => 1, 'total_attempts' => 2 ],
            'writer',
            'Provider failed',
        ) ];
        yield 'cache degraded' => [ self::payload(
            ExecutorEventKind::CacheDegraded,
            agentName: 'writer',
            message: 'Cache unavailable',
        ) ];
        yield 'stream gap' => [ self::payload(
            ExecutorEventKind::StreamGap,
            message: 'Stream history gap',
        ) ];
        yield 'workflow completed with zero duration' => [ self::payload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'output' => null, 'duration_ms' => 0 ],
        ) ];
        yield 'workflow failed with zero duration' => [ self::payload(
            ExecutorEventKind::WorkflowFailed,
            [ 'duration_ms' => 0 ],
            message: 'Execution failed',
        ) ];
        yield 'workflow cancelled' => [ self::payload(
            ExecutorEventKind::WorkflowCancelled,
            [ 'duration_ms' => 0 ],
            message: 'Workflow cancelled',
        ) ];
        yield 'workflow cancelled without optional data' => [ self::payload(
            ExecutorEventKind::WorkflowCancelled,
            message: 'Workflow cancelled',
        ) ];
        yield 'workflow started with explicitly present empty data' => [ [
            'kind' => ExecutorEventKind::WorkflowStarted->value,
            'timestamp_ms' => self::TIMESTAMP_MS,
            'data' => [],
        ] ];
        yield 'context compaction started without optional source agent' => [ self::payload(
            ExecutorEventKind::ContextCompactionStarted,
            [ 'model' => 'fast' ],
            'writer',
        ) ];
        yield 'agent file created without optional bytes' => [ self::payload(
            ExecutorEventKind::AgentFileCreated,
            [ 'filename' => 'report.txt', 'purpose' => 'analysis' ],
            'writer',
        ) ];
        yield 'agent started without optional iteration' => [ self::payload(
            ExecutorEventKind::AgentStarted,
            [ 'model' => 'fast', 'tools' => [] ],
            'writer',
        ) ];
        yield 'workflow failed without optional data' => [ self::payload(
            ExecutorEventKind::WorkflowFailed,
            message: 'Execution failed',
        ) ];
        yield 'MCP call started with empty argument names' => [ self::payload(ExecutorEventKind::McpCallStarted, [
            'operation' => 'read',
            'target_name' => 'readme',
            'server_name' => 'filesystem',
            'item_name' => 'README.md',
            'argument_names' => [],
        ]) ];
    }

    public function test_it_round_trips_typed_diagnostics_with_provider_context_and_cause(): void
    {
        $payload = self::payload(
            ExecutorEventKind::WorkflowFailed,
            [ 'duration_ms' => 42 ],
            message: 'Provider retries exhausted',
        );
        $payload[ 'diagnostic' ] = [
            'code' => 'provider_retries_exhausted',
            'stage' => 'model',
            'severity' => 'error',
            'retryability' => 'safe',
            'message' => 'Provider retries exhausted',
            'subject' => [
                'type' => 'provider',
                'agent_name' => 'writer',
                'provider_name' => 'openai',
                'model_name' => 'gpt-test',
                'attempt' => 3,
                'http_status' => 503,
            ],
            'retry_after_ms' => 250,
            'cause' => [
                'code' => 'model_provider_failed',
                'stage' => 'model',
                'severity' => 'error',
                'retryability' => 'safe',
                'message' => 'HTTP 503',
                'subject' => [
                    'type' => 'provider',
                    'agent_name' => 'writer',
                    'provider_name' => 'openai',
                    'model_name' => 'gpt-test',
                    'attempt' => 3,
                    'http_status' => 503,
                ],
            ],
        ];

        $event = ExecutorEvent::fromArray($payload);

        $this->assertSame(ExecutorDiagnosticCode::ProviderRetriesExhausted, $event->diagnostic?->code);
        $this->assertSame(DiagnosticRetryability::Safe, $event->diagnostic?->retryability);
        $this->assertSame(503, $event->diagnostic?->subject->httpStatus);
        $this->assertSame(ExecutorDiagnosticCode::ModelProviderFailed, $event->diagnostic?->cause?->code);
        $this->assertSame(
            self::normalizeJsonValue($payload),
            self::normalizeJsonValue($event->toArray()),
        );
    }

    #[DataProvider('diagnosticSubjectProvider')]
    public function test_it_round_trips_every_diagnostic_subject_variant(array $subject): void
    {
        $diagnosticPayload = [
            'code' => 'internal_error',
            'stage' => 'internal',
            'severity' => 'error',
            'retryability' => 'unknown',
            'message' => 'Executor failed',
            'subject' => $subject,
        ];

        $this->assertSame(
            $diagnosticPayload,
            ExecutorDiagnostic::fromArray($diagnosticPayload)->toArray(),
        );
    }

    public static function diagnosticSubjectProvider(): iterable
    {
        yield 'workflow' => [ [ 'type' => 'workflow' ] ];
        yield 'agent' => [ [ 'type' => 'agent', 'agent_name' => 'writer', 'iteration_index' => 0 ] ];
        yield 'provider' => [ [
            'type' => 'provider',
            'agent_name' => 'writer',
            'provider_name' => 'openai',
            'model_name' => 'gpt-test',
            'attempt' => 1,
            'http_status' => 503,
        ] ];
        yield 'tool' => [ [ 'type' => 'tool', 'agent_name' => 'writer', 'tool_name' => 'search' ] ];
        yield 'MCP' => [ [
            'type' => 'mcp',
            'agent_name' => 'writer',
            'server_name' => 'filesystem',
            'target_name' => 'readme',
        ] ];
        yield 'cache' => [ [ 'type' => 'cache', 'operation' => 'read' ] ];
        yield 'stream' => [ [
            'type' => 'stream',
            'requested_after' => 0,
            'oldest_available' => 1,
        ] ];
    }

    public function test_it_keeps_all_diagnostic_enums_synchronized(): void
    {
        $this->assertSame([
            'invalid_workflow',
            'invalid_input',
            'invalid_secrets',
            'invalid_output',
            'invalid_configuration',
            'model_provider_failed',
            'model_rejected',
            'provider_rate_limited',
            'provider_retries_exhausted',
            'tool_failed',
            'mcp_failed',
            'cache_unavailable',
            'stream_gap',
            'stream_expired',
            'stream_capacity_exceeded',
            'unknown_run',
            'cancellation_conflict',
            'event_too_large',
            'cancelled',
            'internal_panic',
            'internal_error',
        ], array_column(ExecutorDiagnosticCode::cases(), 'value'));
        $this->assertSame([
            'planning',
            'input',
            'secrets',
            'agent',
            'model',
            'tool',
            'mcp',
            'cache',
            'output',
            'stream',
            'cancellation',
            'internal',
        ], array_column(ExecutorStage::cases(), 'value'));
        $this->assertSame([ 'warning', 'error' ], array_column(DiagnosticSeverity::cases(), 'value'));
        $this->assertSame([ 'never', 'safe', 'after_delay', 'unknown' ], array_column(DiagnosticRetryability::cases(), 'value'));
        $this->assertSame([
            'workflow',
            'agent',
            'provider',
            'tool',
            'mcp',
            'cache',
            'stream',
            'event',
        ], array_column(ExecutorDiagnosticSubjectKind::cases(), 'value'));
        $this->assertSame([ 'connect', 'read', 'write', 'purge' ], array_column(CacheOperation::cases(), 'value'));
        $this->assertSame([ 'prompt', 'resource' ], array_column(McpImportKind::cases(), 'value'));
        $this->assertSame([ 'call', 'read', 'render' ], array_column(McpOperation::cases(), 'value'));
        $this->assertSame(
            [ 'null', 'boolean', 'number', 'string', 'array', 'object' ],
            array_column(EventValueKind::cases(), 'value'),
        );
    }

    public function test_it_parses_event_too_large_byte_counts_without_output_payloads(): void
    {
        $secretSentinel = 'superwire-secret-sentinel';

        $message = 'serialized public executor event requires 245761 bytes, exceeding the maximum of 245760 bytes';
        $payload = [
            'kind' => 'workflow_failed',
            'timestamp_ms' => self::TIMESTAMP_MS,
            'message' => $message,
            'diagnostic' => [
                'code' => 'event_too_large',
                'stage' => 'output',
                'severity' => 'error',
                'retryability' => 'never',
                'message' => $message,
                'subject' => [
                    'type' => 'event',
                    'actual_bytes' => 245_761,
                    'maximum_bytes' => ExecutorRuntimeLimits::SERVER_MAXIMUM_SERIALIZED_PUBLIC_EVENT_BYTES,
                ],
            ],
        ];
        $event = ExecutorEvent::fromArray($payload, eventIdentifier: 19);
        $serializedEvent = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        $this->assertSame(ExecutorDiagnosticCode::EventTooLarge, $event->diagnostic?->code);
        $this->assertSame(245_761, $event->diagnostic?->subject->actualBytes);
        $this->assertSame(ExecutorRuntimeLimits::SERVER_MAXIMUM_SERIALIZED_PUBLIC_EVENT_BYTES, $event->diagnostic?->subject->maximumBytes);
        $this->assertArrayNotHasKey('data', $event->toArray());
        $this->assertStringNotContainsString($secretSentinel, $serializedEvent);
    }

    public function test_it_rejects_unknown_future_event_kinds_with_protocol_context(): void
    {
        try {
            ExecutorEvent::fromArray([
                'kind' => 'future_event',
                'timestamp_ms' => self::TIMESTAMP_MS,
            ], eventIdentifier: 17);
            $this->fail('unknown executor event kind should throw');
        } catch (ExecutorProtocolException $exception) {
            $this->assertSame('future_event', $exception->eventKind);
            $this->assertSame(17, $exception->eventIdentifier);
        }
    }

    #[DataProvider('malformedEnvelopeProvider')]
    public function test_it_rejects_envelopes_that_violate_event_contracts(array $payload, string $expectedMessage): void
    {
        $this->expectException(ExecutorProtocolException::class);
        $this->expectExceptionMessage($expectedMessage);

        ExecutorEvent::fromArray($payload);
    }

    public static function malformedEnvelopeProvider(): iterable
    {
        $missingAgentNamePayload = self::payload(
            ExecutorEventKind::AgentStarted,
            [ 'model' => 'fast', 'tools' => [] ],
            agentName: 'writer',
        );
        unset($missingAgentNamePayload[ 'agent_name' ]);

        yield 'missing required agent name' => [ $missingAgentNamePayload, 'agent_name' ];
        yield 'message on successful event' => [
            [
                'kind' => ExecutorEventKind::WorkflowStarted->value,
                'timestamp_ms' => self::TIMESTAMP_MS,
                'message' => 'unexpected',
            ],
            'failure fields',
        ];
        $mismatchedMessagePayload = self::payload(ExecutorEventKind::WorkflowFailed, message: 'Execution failed');
        $mismatchedMessagePayload[ 'message' ] = 'Different message';

        yield 'failure message does not match diagnostic' => [ $mismatchedMessagePayload, 'must equal' ];
    }

    #[DataProvider('outputEventProvider')]
    public function test_it_exposes_only_final_workflow_output(array $payload, mixed $expectedOutput): void
    {
        $this->assertSame($expectedOutput, ExecutorEvent::fromArray($payload)->output());
    }

    public static function outputEventProvider(): iterable
    {
        yield 'agent loop metadata' => [
            self::payload(
                ExecutorEventKind::AgentLoopCompleted,
                [ 'result_kind' => 'array', 'item_count' => 1, 'duration_ms' => 1, 'iteration_count' => 1 ],
                'writer',
            ),
            null,
        ];
        yield 'agent metadata' => [
            self::payload(
                ExecutorEventKind::AgentCompleted,
                [ 'result_kind' => 'object', 'item_count' => 1, 'duration_ms' => 1, 'cache_hit' => false ],
                'writer',
            ),
            null,
        ];
        yield 'workflow' => [
            self::payload(
                ExecutorEventKind::WorkflowCompleted,
                [ 'output' => [ 'value' => 'workflow' ], 'duration_ms' => 1 ],
            ),
            [ 'value' => 'workflow' ],
        ];
        yield 'non-output event' => [ self::payload(ExecutorEventKind::WorkflowStarted), null ];
    }

    public function test_it_requires_a_non_negative_integer_timestamp(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('timestamp_ms');

        ExecutorEvent::fromArray([ 'kind' => ExecutorEventKind::WorkflowStarted->value ]);
    }

    public function test_it_requires_all_canonical_event_data_fields_even_when_values_can_be_null(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('output');

        ExecutorEvent::fromArray(self::payload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'duration_ms' => 0 ],
        ));
    }

    public function test_it_requires_failure_messages_at_the_envelope_level(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('message');

        ExecutorEvent::fromArray([
            'kind' => ExecutorEventKind::WorkflowFailed->value,
            'timestamp_ms' => self::TIMESTAMP_MS,
        ]);
    }

    public function test_terminal_state_comes_from_the_event_kind(): void
    {
        $completedEvent = ExecutorEvent::fromArray(self::payload(
            ExecutorEventKind::WorkflowCompleted,
            [ 'output' => null, 'duration_ms' => 0 ],
        ));
        $cancelledEvent = ExecutorEvent::fromArray(self::payload(
            ExecutorEventKind::WorkflowCancelled,
            [ 'duration_ms' => 0 ],
            message: 'Workflow cancelled',
        ));
        $startedEvent = ExecutorEvent::fromArray(self::payload(ExecutorEventKind::WorkflowStarted));

        $this->assertTrue($completedEvent->isTerminal());
        $this->assertTrue($cancelledEvent->isTerminal());
        $this->assertFalse($startedEvent->isTerminal());
    }

    private static function payload(
        ExecutorEventKind $kind,
        ?array $data = null,
        ?string $agentName = null,
        ?string $message = null,
    ): array
    {
        if ($kind->requiresFailureEnvelope()) {
            $message ??= $kind->value;
        }

        $payload = [
            'kind' => $kind->value,
            'timestamp_ms' => self::TIMESTAMP_MS,
        ];

        if ($agentName !== null) {
            $payload[ 'agent_name' ] = $agentName;
        }

        if ($message !== null) {
            $payload[ 'message' ] = $message;
        }

        if ($kind->requiresFailureEnvelope()) {
            $payload[ 'diagnostic' ] = self::diagnostic($kind, $agentName, $message);
        }

        if ($data !== null) {
            $payload[ 'data' ] = $data;
        }

        return $payload;
    }

    private static function diagnostic(ExecutorEventKind $kind, ?string $agentName, string $message): array
    {
        $diagnostic = match ($kind) {
            ExecutorEventKind::AgentLoopFailed,
            ExecutorEventKind::AgentFailed => [ 'internal_error', 'agent', [ 'type' => 'agent', 'agent_name' => $agentName ] ],
            ExecutorEventKind::AgentLoopCancelled,
            ExecutorEventKind::AgentCancelled => [ 'cancelled', 'cancellation', [ 'type' => 'agent', 'agent_name' => $agentName ] ],
            ExecutorEventKind::ContextCompactionFailed,
            ExecutorEventKind::WorkflowFailed => [ 'internal_error', 'internal', [ 'type' => 'workflow' ] ],
            ExecutorEventKind::ToolCallFailed,
            ExecutorEventKind::McpToolValidationFailed => [
                'tool_failed',
                'tool',
                [ 'type' => 'tool', 'agent_name' => $agentName, 'tool_name' => 'search' ],
            ],
            ExecutorEventKind::McpToolSchemaFetchFailed,
            ExecutorEventKind::McpCallFailed => [ 'mcp_failed', 'mcp', [ 'type' => 'mcp' ] ],
            ExecutorEventKind::ProviderAttemptFailed => [
                'model_provider_failed',
                'model',
                [ 'type' => 'provider', 'agent_name' => $agentName ],
            ],
            ExecutorEventKind::CacheDegraded => [ 'cache_unavailable', 'cache', [ 'type' => 'cache', 'operation' => 'read' ] ],
            ExecutorEventKind::StreamGap => [ 'stream_gap', 'stream', [ 'type' => 'stream' ] ],
            ExecutorEventKind::WorkflowCancelled => [ 'cancelled', 'cancellation', [ 'type' => 'workflow' ] ],
            default => throw new \LogicException(sprintf('Unexpected failure event kind `%s`.', $kind->value)),
        };

        return [
            'code' => $diagnostic[ 0 ],
            'stage' => $diagnostic[ 1 ],
            'severity' => $kind === ExecutorEventKind::CacheDegraded ? 'warning' : 'error',
            'retryability' => 'never',
            'message' => $message,
            'subject' => $diagnostic[ 2 ],
        ];
    }

    private static function normalizeJsonValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $normalizedValue = array_map(self::normalizeJsonValue(...), $value);

        if (!array_is_list($normalizedValue)) {
            ksort($normalizedValue);
        }

        return $normalizedValue;
    }
}
