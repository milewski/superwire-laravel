<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Enums;

enum ExecutorEventKind: string
{
    case WorkflowStarted = 'workflow_started';
    case WorkflowPlanned = 'workflow_planned';
    case AgentLoopStarted = 'agent_loop_started';
    case AgentLoopCompleted = 'agent_loop_completed';
    case AgentLoopFailed = 'agent_loop_failed';
    case AgentLoopCancelled = 'agent_loop_cancelled';
    case ContextCompactionStarted = 'context_compaction_started';
    case ContextCompactionCompleted = 'context_compaction_completed';
    case ContextCompactionFailed = 'context_compaction_failed';
    case AgentFileCreated = 'agent_file_created';
    case AgentFileDeleted = 'agent_file_deleted';
    case AgentStarted = 'agent_started';
    case AgentCompleted = 'agent_completed';
    case AgentFailed = 'agent_failed';
    case AgentCancelled = 'agent_cancelled';
    case ToolCallStarted = 'tool_call_started';
    case ToolCallFailed = 'tool_call_failed';
    case ToolCallCompleted = 'tool_call_completed';
    case McpToolSchemaFetchStarted = 'mcp_tool_schema_fetch_started';
    case McpToolSchemaFetchFailed = 'mcp_tool_schema_fetch_failed';
    case McpToolSchemaFetchCompleted = 'mcp_tool_schema_fetch_completed';
    case McpToolValidationStarted = 'mcp_tool_validation_started';
    case McpToolValidationFailed = 'mcp_tool_validation_failed';
    case McpToolValidationCompleted = 'mcp_tool_validation_completed';
    case McpCallStarted = 'mcp_call_started';
    case McpCallFailed = 'mcp_call_failed';
    case McpCallCompleted = 'mcp_call_completed';
    case ProviderAttemptStarted = 'provider_attempt_started';
    case ProviderAttemptCompleted = 'provider_attempt_completed';
    case ProviderAttemptFailed = 'provider_attempt_failed';
    case CacheDegraded = 'cache_degraded';
    case StreamGap = 'stream_gap';
    case WorkflowCompleted = 'workflow_completed';
    case WorkflowFailed = 'workflow_failed';
    case WorkflowCancelled = 'workflow_cancelled';

    public function isTerminal(): bool
    {
        return $this === self::WorkflowCompleted || $this === self::WorkflowFailed || $this === self::WorkflowCancelled;
    }

    public function requiresAgentName(): bool
    {
        return match ($this) {
            self::AgentLoopStarted,
            self::AgentLoopCompleted,
            self::AgentLoopFailed,
            self::AgentLoopCancelled,
            self::ContextCompactionStarted,
            self::ContextCompactionCompleted,
            self::ContextCompactionFailed,
            self::AgentFileCreated,
            self::AgentFileDeleted,
            self::AgentStarted,
            self::AgentCompleted,
            self::AgentFailed,
            self::AgentCancelled,
            self::ToolCallStarted,
            self::ToolCallFailed,
            self::ToolCallCompleted,
            self::McpToolValidationStarted,
            self::McpToolValidationFailed,
            self::McpToolValidationCompleted,
            self::ProviderAttemptStarted,
            self::ProviderAttemptCompleted,
            self::ProviderAttemptFailed => true,
            default => false,
        };
    }

    public function allowsAgentName(): bool
    {
        return match ($this) {
            self::McpCallStarted,
            self::McpCallFailed,
            self::McpCallCompleted,
            self::CacheDegraded => true,
            default => $this->requiresAgentName(),
        };
    }

    public function requiresFailureEnvelope(): bool
    {
        return match ($this) {
            self::AgentLoopFailed,
            self::AgentLoopCancelled,
            self::ContextCompactionFailed,
            self::AgentFailed,
            self::AgentCancelled,
            self::ToolCallFailed,
            self::McpToolSchemaFetchFailed,
            self::McpToolValidationFailed,
            self::McpCallFailed,
            self::ProviderAttemptFailed,
            self::CacheDegraded,
            self::StreamGap,
            self::WorkflowFailed,
            self::WorkflowCancelled => true,
            default => false,
        };
    }

    public function expectedDiagnosticCode(): ?ExecutorDiagnosticCode
    {
        return match ($this) {
            self::AgentLoopCancelled,
            self::AgentCancelled,
            self::WorkflowCancelled => ExecutorDiagnosticCode::Cancelled,
            self::ToolCallFailed,
            self::McpToolValidationFailed => ExecutorDiagnosticCode::ToolFailed,
            self::McpToolSchemaFetchFailed,
            self::McpCallFailed => ExecutorDiagnosticCode::McpFailed,
            self::CacheDegraded => ExecutorDiagnosticCode::CacheUnavailable,
            self::StreamGap => ExecutorDiagnosticCode::StreamGap,
            default => null,
        };
    }

    public function expectedDiagnosticStage(): ?ExecutorStage
    {
        return match ($this) {
            self::AgentLoopCancelled,
            self::AgentCancelled,
            self::WorkflowCancelled => ExecutorStage::Cancellation,
            self::ToolCallFailed,
            self::McpToolValidationFailed => ExecutorStage::Tool,
            self::McpToolSchemaFetchFailed,
            self::McpCallFailed => ExecutorStage::Mcp,
            self::CacheDegraded => ExecutorStage::Cache,
            self::StreamGap => ExecutorStage::Stream,
            default => null,
        };
    }

    public function expectedDiagnosticSubjectKind(): ?ExecutorDiagnosticSubjectKind
    {
        return match ($this) {
            self::ProviderAttemptFailed => ExecutorDiagnosticSubjectKind::Provider,
            self::ToolCallFailed,
            self::McpToolValidationFailed => ExecutorDiagnosticSubjectKind::Tool,
            self::McpToolSchemaFetchFailed,
            self::McpCallFailed => ExecutorDiagnosticSubjectKind::Mcp,
            self::CacheDegraded => ExecutorDiagnosticSubjectKind::Cache,
            self::StreamGap => ExecutorDiagnosticSubjectKind::Stream,
            default => null,
        };
    }

    public function expectedDiagnosticSeverity(): ?DiagnosticSeverity
    {
        return match (true) {
            $this === self::CacheDegraded => DiagnosticSeverity::Warning,
            $this->requiresFailureEnvelope() => DiagnosticSeverity::Error,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public function requiredDataFields(): array
    {
        return match ($this) {
            self::WorkflowStarted, self::WorkflowFailed, self::CacheDegraded, self::StreamGap => [],
            self::WorkflowPlanned => [ 'agent_execution_order', 'mcp_imports', 'steps' ],
            self::AgentLoopStarted => [ 'iteration_count', 'binding_names' ],
            self::AgentLoopCompleted => [ 'result_kind', 'item_count', 'duration_ms', 'iteration_count' ],
            self::AgentLoopFailed, self::AgentLoopCancelled => [ 'duration_ms' ],
            self::ContextCompactionStarted => [ 'model' ],
            self::ContextCompactionCompleted => [ 'result_kind', 'duration_ms' ],
            self::ContextCompactionFailed => [ 'duration_ms' ],
            self::AgentFileCreated => [ 'filename', 'purpose' ],
            self::AgentFileDeleted => [ 'filename', 'purpose' ],
            self::AgentStarted => [ 'model', 'tools' ],
            self::AgentCompleted => [ 'result_kind', 'duration_ms', 'cache_hit' ],
            self::AgentFailed, self::AgentCancelled => [ 'duration_ms' ],
            self::ToolCallStarted => [ 'tool_name', 'argument_names' ],
            self::ToolCallFailed => [ 'tool_name', 'duration_ms' ],
            self::ToolCallCompleted => [ 'tool_name', 'result_kind', 'duration_ms' ],
            self::McpToolSchemaFetchStarted => [ 'server_name' ],
            self::McpToolSchemaFetchFailed => [ 'server_name', 'duration_ms' ],
            self::McpToolSchemaFetchCompleted => [ 'server_name', 'tool_count', 'duration_ms' ],
            self::McpToolValidationStarted => [ 'tool_name', 'argument_names' ],
            self::McpToolValidationFailed => [ 'tool_name', 'duration_ms' ],
            self::McpToolValidationCompleted => [ 'tool_name', 'duration_ms' ],
            self::McpCallStarted => [ 'operation', 'target_name', 'server_name', 'item_name', 'argument_names' ],
            self::McpCallFailed => [
                'operation',
                'target_name',
                'server_name',
                'item_name',
                'argument_names',
                'duration_ms',
            ],
            self::McpCallCompleted => [
                'operation',
                'target_name',
                'server_name',
                'item_name',
                'argument_names',
                'result_kind',
                'duration_ms',
            ],
            self::ProviderAttemptStarted, self::ProviderAttemptFailed => [
                'provider_name',
                'model_name',
                'attempt',
                'total_attempts',
            ],
            self::ProviderAttemptCompleted => [
                'provider_name',
                'model_name',
                'attempt',
                'total_attempts',
                'duration_ms',
            ],
            self::WorkflowCompleted => [ 'output', 'duration_ms' ],
            self::WorkflowCancelled => [],
        };
    }
}
