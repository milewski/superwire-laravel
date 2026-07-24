<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use Superwire\Laravel\Data\ExecutorDiagnostic;
use Superwire\Laravel\Data\Events\AgentCompletedEvent;
use Superwire\Laravel\Data\Events\AgentFileCreatedEvent;
use Superwire\Laravel\Data\Events\AgentFileDeletedEvent;
use Superwire\Laravel\Data\Events\AgentLoopCompletedEvent;
use Superwire\Laravel\Data\Events\AgentLoopStartedEvent;
use Superwire\Laravel\Data\Events\AgentStartedEvent;
use Superwire\Laravel\Data\Events\AgentTerminatedEvent;
use Superwire\Laravel\Data\Events\CacheDegradedEvent;
use Superwire\Laravel\Data\Events\ContextCompactionCompletedEvent;
use Superwire\Laravel\Data\Events\ContextCompactionFailedEvent;
use Superwire\Laravel\Data\Events\ContextCompactionStartedEvent;
use Superwire\Laravel\Data\Events\McpCallCompletedEvent;
use Superwire\Laravel\Data\Events\McpCallFailedEvent;
use Superwire\Laravel\Data\Events\McpCallStartedEvent;
use Superwire\Laravel\Data\Events\McpToolSchemaFetchCompletedEvent;
use Superwire\Laravel\Data\Events\McpToolSchemaFetchFailedEvent;
use Superwire\Laravel\Data\Events\McpToolSchemaFetchStartedEvent;
use Superwire\Laravel\Data\Events\McpToolValidationCompletedEvent;
use Superwire\Laravel\Data\Events\McpToolValidationFailedEvent;
use Superwire\Laravel\Data\Events\McpToolValidationStartedEvent;
use Superwire\Laravel\Data\Events\ToolCallCompletedEvent;
use Superwire\Laravel\Data\Events\ToolCallFailedEvent;
use Superwire\Laravel\Data\Events\ToolCallStartedEvent;
use Superwire\Laravel\Data\Events\ProviderAttemptEvent;
use Superwire\Laravel\Data\Events\StreamGapEvent;
use Superwire\Laravel\Data\Events\WorkflowCompletedEvent;
use Superwire\Laravel\Data\Events\WorkflowFailedEvent;
use Superwire\Laravel\Data\Events\WorkflowPlannedEvent;
use Superwire\Laravel\Data\Events\WorkflowStartedEvent;
use Superwire\Laravel\Data\Events\WorkflowCancelledEvent;
use Superwire\Laravel\Enums\ExecutorEventKind;

use TypeError;
use ValueError;

final readonly class ExecutorEvent
{
    /**
     * @param AgentCompletedEvent|AgentFileCreatedEvent|AgentFileDeletedEvent|AgentLoopCompletedEvent|AgentLoopStartedEvent|AgentStartedEvent|AgentTerminatedEvent|CacheDegradedEvent|ContextCompactionCompletedEvent|ContextCompactionFailedEvent|ContextCompactionStartedEvent|McpCallCompletedEvent|McpCallFailedEvent|McpCallStartedEvent|McpToolSchemaFetchCompletedEvent|McpToolSchemaFetchFailedEvent|McpToolSchemaFetchStartedEvent|McpToolValidationCompletedEvent|McpToolValidationFailedEvent|McpToolValidationStartedEvent|ProviderAttemptEvent|StreamGapEvent|ToolCallCompletedEvent|ToolCallFailedEvent|ToolCallStartedEvent|WorkflowCancelledEvent|WorkflowCompletedEvent|WorkflowFailedEvent|WorkflowPlannedEvent|WorkflowStartedEvent $event
     */
    public function __construct(
        public ExecutorEventKind $kind,
        public int $timestampMs,
        public ?string $agentName,
        public ?string $message,
        public object $event,
        public ?ExecutorDiagnostic $diagnostic = null,
        public ?string $runIdentifier = null,
        public ?int $eventIdentifier = null,
        private bool $dataWasPresent = false,
    )
    {
    }

    public static function fromArray(
        array $payload,
        ?string $runIdentifier = null,
        ?int $eventIdentifier = null,
    ): self
    {
        $kindValue = $payload[ 'kind' ] ?? null;

        if (!is_string($kindValue)) {
            throw new ExecutorProtocolException(
                'Executor event field `kind` must be a string.',
                eventIdentifier: $eventIdentifier,
            );
        }

        try {
            $kind = ExecutorEventKind::from($kindValue);
        } catch (ValueError $exception) {
            throw new ExecutorProtocolException(
                sprintf('Unknown executor event kind `%s`.', $kindValue),
                eventKind: $kindValue,
                eventIdentifier: $eventIdentifier,
                previous: $exception,
            );
        }

        $timestampMs = $payload[ 'timestamp_ms' ] ?? null;

        if (!is_int($timestampMs) || $timestampMs < 0) {
            throw new ExecutorProtocolException(
                'Executor event field `timestamp_ms` must be a non-negative integer.',
                eventKind: $kindValue,
                eventIdentifier: $eventIdentifier,
            );
        }

        $agentName = self::optionalString($payload, 'agent_name', $kindValue, $eventIdentifier);
        $message = self::optionalString($payload, 'message', $kindValue, $eventIdentifier);
        $diagnosticData = $payload[ 'diagnostic' ] ?? null;

        if ($diagnosticData !== null && !is_array($diagnosticData)) {
            throw new ExecutorProtocolException(
                'Executor event field `diagnostic` must be a JSON object when present.',
                eventKind: $kindValue,
                eventIdentifier: $eventIdentifier,
            );
        }

        try {
            $diagnostic = $diagnosticData === null ? null : ExecutorDiagnostic::fromArray($diagnosticData);
        } catch (ExecutorProtocolException $exception) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` contains an invalid diagnostic: %s', $kindValue, $exception->getMessage()),
                eventKind: $kindValue,
                eventIdentifier: $eventIdentifier,
                previous: $exception,
            );
        }

        self::validateEnvelope($kind, $agentName, $message, $diagnostic, $eventIdentifier);

        $dataWasPresent = array_key_exists('data', $payload);
        $data = $dataWasPresent ? $payload[ 'data' ] : [];

        if (!is_array($data)) {
            throw new ExecutorProtocolException(
                'Executor event field `data` must be a JSON object when present.',
                eventKind: $kindValue,
                eventIdentifier: $eventIdentifier,
            );
        }

        foreach ($kind->requiredDataFields() as $requiredFieldName) {
            if (!array_key_exists($requiredFieldName, $data)) {
                throw new ExecutorProtocolException(
                    sprintf(
                        'Executor event `%s` data is missing required field `%s`.',
                        $kind->value,
                        $requiredFieldName,
                    ),
                    eventKind: $kindValue,
                    eventIdentifier: $eventIdentifier,
                );
            }
        }

        try {
            $event = match ($kind) {
                ExecutorEventKind::WorkflowStarted => new WorkflowStartedEvent(),
                ExecutorEventKind::WorkflowPlanned => WorkflowPlannedEvent::fromArray($data),
                ExecutorEventKind::AgentLoopStarted => AgentLoopStartedEvent::fromArray($data),
                ExecutorEventKind::AgentLoopCompleted => AgentLoopCompletedEvent::fromArray($data),
                ExecutorEventKind::AgentLoopFailed,
                ExecutorEventKind::AgentLoopCancelled => AgentTerminatedEvent::fromArray($data),
                ExecutorEventKind::ContextCompactionStarted => ContextCompactionStartedEvent::fromArray($data),
                ExecutorEventKind::ContextCompactionCompleted => ContextCompactionCompletedEvent::fromArray($data),
                ExecutorEventKind::ContextCompactionFailed => ContextCompactionFailedEvent::fromArray(
                    self::requiredMessage($kind, $message),
                    $data,
                ),
                ExecutorEventKind::AgentFileCreated => AgentFileCreatedEvent::fromArray($data),
                ExecutorEventKind::AgentFileDeleted => AgentFileDeletedEvent::fromArray($data),
                ExecutorEventKind::AgentStarted => AgentStartedEvent::fromArray($data),
                ExecutorEventKind::AgentCompleted => AgentCompletedEvent::fromArray($data),
                ExecutorEventKind::AgentFailed,
                ExecutorEventKind::AgentCancelled => AgentTerminatedEvent::fromArray($data),
                ExecutorEventKind::ToolCallStarted => ToolCallStartedEvent::fromArray($data),
                ExecutorEventKind::ToolCallCompleted => ToolCallCompletedEvent::fromArray($data),
                ExecutorEventKind::ToolCallFailed => ToolCallFailedEvent::fromArray($data),
                ExecutorEventKind::McpToolSchemaFetchStarted => McpToolSchemaFetchStartedEvent::fromArray($data),
                ExecutorEventKind::McpToolSchemaFetchCompleted => McpToolSchemaFetchCompletedEvent::fromArray($data),
                ExecutorEventKind::McpToolSchemaFetchFailed => McpToolSchemaFetchFailedEvent::fromArray($data),
                ExecutorEventKind::McpToolValidationStarted => McpToolValidationStartedEvent::fromArray($data),
                ExecutorEventKind::McpToolValidationCompleted => McpToolValidationCompletedEvent::fromArray($data),
                ExecutorEventKind::McpToolValidationFailed => McpToolValidationFailedEvent::fromArray($data),
                ExecutorEventKind::McpCallStarted => McpCallStartedEvent::fromArray($data),
                ExecutorEventKind::McpCallCompleted => McpCallCompletedEvent::fromArray($data),
                ExecutorEventKind::McpCallFailed => McpCallFailedEvent::fromArray($data),
                ExecutorEventKind::ProviderAttemptStarted,
                ExecutorEventKind::ProviderAttemptCompleted,
                ExecutorEventKind::ProviderAttemptFailed => ProviderAttemptEvent::fromArray($data),
                ExecutorEventKind::CacheDegraded => new CacheDegradedEvent(),
                ExecutorEventKind::StreamGap => new StreamGapEvent(),
                ExecutorEventKind::WorkflowCompleted => WorkflowCompletedEvent::fromArray($data),
                ExecutorEventKind::WorkflowFailed => WorkflowFailedEvent::fromArray(
                    self::requiredMessage($kind, $message),
                    $data,
                ),
                ExecutorEventKind::WorkflowCancelled => WorkflowCancelledEvent::fromArray($data),
            };
        } catch (TypeError|ValueError $exception) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` contains invalid data: %s', $kind->value, $exception->getMessage()),
                eventKind: $kindValue,
                eventIdentifier: $eventIdentifier,
                previous: $exception,
            );
        }

        return new self(
            kind: $kind,
            timestampMs: $timestampMs,
            agentName: $agentName,
            message: $message,
            diagnostic: $diagnostic,
            event: $event,
            runIdentifier: $runIdentifier,
            eventIdentifier: $eventIdentifier,
            dataWasPresent: $dataWasPresent,
        );
    }

    public function isTerminal(): bool
    {
        return $this->kind->isTerminal();
    }

    public function output(): mixed
    {
        return $this->event instanceof WorkflowCompletedEvent ? $this->event->output : null;
    }

    public function toArray(): array
    {
        $payload = [
            'kind' => $this->kind->value,
            'timestamp_ms' => $this->timestampMs,
        ];

        if ($this->agentName !== null) {
            $payload[ 'agent_name' ] = $this->agentName;
        }

        if ($this->message !== null) {
            $payload[ 'message' ] = $this->message;
        }
        if ($this->diagnostic !== null) {
            $payload[ 'diagnostic' ] = $this->diagnostic->toArray();
        }

        $eventData = $this->event->toArray();

        if ($this->dataWasPresent || $eventData !== []) {
            $payload[ 'data' ] = $eventData;
        }

        return $payload;
    }

    private static function validateEnvelope(
        ExecutorEventKind $kind,
        ?string $agentName,
        ?string $message,
        ?ExecutorDiagnostic $diagnostic,
        ?int $eventIdentifier,
    ): void
    {
        if ($kind->requiresAgentName() && $agentName === null) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` requires an `agent_name` field.', $kind->value),
                eventKind: $kind->value,
                eventIdentifier: $eventIdentifier,
            );
        }

        if (!$kind->allowsAgentName() && $agentName !== null) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` must not contain an `agent_name` field.', $kind->value),
                eventKind: $kind->value,
                eventIdentifier: $eventIdentifier,
            );
        }

        if (!$kind->requiresFailureEnvelope()) {
            if ($message !== null || $diagnostic !== null) {
                throw new ExecutorProtocolException(
                    sprintf('Executor event `%s` must not contain failure fields.', $kind->value),
                    eventKind: $kind->value,
                    eventIdentifier: $eventIdentifier,
                );
            }

            return;
        }

        if ($message === null || $diagnostic === null) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` requires `message` and `diagnostic` fields.', $kind->value),
                eventKind: $kind->value,
                eventIdentifier: $eventIdentifier,
            );
        }

        if ($message !== $diagnostic->message) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` message must equal its diagnostic message.', $kind->value),
                eventKind: $kind->value,
                eventIdentifier: $eventIdentifier,
            );
        }

        $expectedCode = $kind->expectedDiagnosticCode();
        $expectedStage = $kind->expectedDiagnosticStage();
        $expectedSubjectKind = $kind->expectedDiagnosticSubjectKind();
        $expectedSeverity = $kind->expectedDiagnosticSeverity();

        if ($expectedCode !== null && $diagnostic->code !== $expectedCode) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` requires diagnostic code `%s`.', $kind->value, $expectedCode->value),
                eventKind: $kind->value,
                eventIdentifier: $eventIdentifier,
            );
        }

        if ($expectedStage !== null && $diagnostic->stage !== $expectedStage) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` requires diagnostic stage `%s`.', $kind->value, $expectedStage->value),
                eventKind: $kind->value,
                eventIdentifier: $eventIdentifier,
            );
        }

        if ($expectedSubjectKind !== null && $diagnostic->subject->kind !== $expectedSubjectKind) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` requires diagnostic subject `%s`.', $kind->value, $expectedSubjectKind->value),
                eventKind: $kind->value,
                eventIdentifier: $eventIdentifier,
            );
        }

        if ($expectedSeverity !== null && $diagnostic->severity !== $expectedSeverity) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` requires diagnostic severity `%s`.', $kind->value, $expectedSeverity->value),
                eventKind: $kind->value,
                eventIdentifier: $eventIdentifier,
            );
        }
    }

    private static function optionalString(
        array $payload,
        string $fieldName,
        string $eventKind,
        ?int $eventIdentifier,
    ): ?string
    {
        if (!array_key_exists($fieldName, $payload)) {
            return null;
        }

        $fieldValue = $payload[ $fieldName ];

        if (!is_string($fieldValue)) {
            throw new ExecutorProtocolException(
                sprintf('Executor event field `%s` must be a string when present.', $fieldName),
                eventKind: $eventKind,
                eventIdentifier: $eventIdentifier,
            );
        }

        return $fieldValue;
    }

    private static function requiredMessage(ExecutorEventKind $kind, ?string $message): string
    {
        if ($message === null) {
            throw new ExecutorProtocolException(
                sprintf('Executor event `%s` requires a top-level `message` field.', $kind->value),
                eventKind: $kind->value,
            );
        }

        return $message;
    }
}
