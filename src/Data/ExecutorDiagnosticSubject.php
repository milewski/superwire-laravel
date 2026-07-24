<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data;

use Superwire\Laravel\Enums\CacheOperation;
use Superwire\Laravel\Enums\ExecutorDiagnosticSubjectKind;
use Superwire\Laravel\Runtime\ExecutorProtocolException;
use ValueError;

final readonly class ExecutorDiagnosticSubject
{
    public function __construct(
        public ExecutorDiagnosticSubjectKind $kind,
        public ?string $agentName = null,
        public ?int $iterationIndex = null,
        public ?string $providerName = null,
        public ?string $modelName = null,
        public ?int $attempt = null,
        public ?int $httpStatus = null,
        public ?string $toolName = null,
        public ?string $serverName = null,
        public ?string $targetName = null,
        public ?CacheOperation $cacheOperation = null,
        public ?int $requestedAfter = null,
        public ?int $oldestAvailable = null,
        public ?int $actualBytes = null,
        public ?int $maximumBytes = null,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        $kindValue = self::requiredString($data, 'type');

        try {
            $kind = ExecutorDiagnosticSubjectKind::from($kindValue);
        } catch (ValueError $exception) {
            throw new ExecutorProtocolException(
                sprintf('Unknown executor diagnostic subject type `%s`.', $kindValue),
                previous: $exception,
            );
        }

        $agentName = self::optionalString($data, 'agent_name');
        $iterationIndex = self::optionalInteger($data, 'iteration_index');
        $providerName = self::optionalString($data, 'provider_name');
        $modelName = self::optionalString($data, 'model_name');
        $attempt = self::optionalInteger($data, 'attempt');
        $httpStatus = self::optionalInteger($data, 'http_status');
        $toolName = self::optionalString($data, 'tool_name');
        $serverName = self::optionalString($data, 'server_name');
        $targetName = self::optionalString($data, 'target_name');
        $requestedAfter = self::optionalInteger($data, 'requested_after');
        $oldestAvailable = self::optionalInteger($data, 'oldest_available');
        $actualBytes = self::optionalInteger($data, 'actual_bytes');
        $maximumBytes = self::optionalInteger($data, 'maximum_bytes');

        if (($kind === ExecutorDiagnosticSubjectKind::Agent || $kind === ExecutorDiagnosticSubjectKind::Provider)
            && $agentName === null) {
            throw new ExecutorProtocolException(
                sprintf('Executor diagnostic subject `%s` requires `agent_name`.', $kind->value),
            );
        }

        if ($kind === ExecutorDiagnosticSubjectKind::Tool && $toolName === null) {
            throw new ExecutorProtocolException('Executor diagnostic subject `tool` requires `tool_name`.');
        }

        if ($iterationIndex !== null && $iterationIndex < 0) {
            throw new ExecutorProtocolException('Executor diagnostic subject `iteration_index` must be non-negative.');
        }

        if ($attempt !== null && $attempt < 1) {
            throw new ExecutorProtocolException('Executor diagnostic subject `attempt` must be positive.');
        }

        if ($httpStatus !== null && ($httpStatus < 0 || $httpStatus > 65_535)) {
            throw new ExecutorProtocolException('Executor diagnostic subject `http_status` must fit an unsigned 16-bit integer.');
        }

        if ($requestedAfter !== null && $requestedAfter < 0) {
            throw new ExecutorProtocolException('Executor diagnostic subject `requested_after` must be non-negative.');
        }

        if ($oldestAvailable !== null && $oldestAvailable < 0) {
            throw new ExecutorProtocolException('Executor diagnostic subject `oldest_available` must be non-negative.');
        }

        if ($kind === ExecutorDiagnosticSubjectKind::Event
            && ($actualBytes === null || $actualBytes < 0 || $maximumBytes === null || $maximumBytes < 1)) {
            throw new ExecutorProtocolException(
                'Executor diagnostic subject `event` requires non-negative `actual_bytes` and positive `maximum_bytes`.',
            );
        }

        $cacheOperation = null;

        if ($kind === ExecutorDiagnosticSubjectKind::Cache) {
            $operationValue = self::requiredString($data, 'operation');

            try {
                $cacheOperation = CacheOperation::from($operationValue);
            } catch (ValueError $exception) {
                throw new ExecutorProtocolException(
                    sprintf('Unknown executor cache operation `%s`.', $operationValue),
                    previous: $exception,
                );
            }
        }

        return new self(
            kind: $kind,
            agentName: $agentName,
            iterationIndex: $iterationIndex,
            providerName: $providerName,
            modelName: $modelName,
            attempt: $attempt,
            httpStatus: $httpStatus,
            toolName: $toolName,
            serverName: $serverName,
            targetName: $targetName,
            cacheOperation: $cacheOperation,
            requestedAfter: $requestedAfter,
            oldestAvailable: $oldestAvailable,
            actualBytes: $actualBytes,
            maximumBytes: $maximumBytes,
        );
    }

    private static function requiredString(array $data, string $fieldName): string
    {
        $fieldValue = self::optionalString($data, $fieldName);

        if ($fieldValue === null) {
            throw new ExecutorProtocolException(
                sprintf('Executor diagnostic subject field `%s` must be a string.', $fieldName),
            );
        }

        return $fieldValue;
    }

    private static function optionalString(array $data, string $fieldName): ?string
    {
        if (!array_key_exists($fieldName, $data)) {
            return null;
        }

        $fieldValue = $data[ $fieldName ];

        if (!is_string($fieldValue)) {
            throw new ExecutorProtocolException(
                sprintf('Executor diagnostic subject field `%s` must be a string when present.', $fieldName),
            );
        }

        return $fieldValue;
    }

    private static function optionalInteger(array $data, string $fieldName): ?int
    {
        if (!array_key_exists($fieldName, $data)) {
            return null;
        }

        $fieldValue = $data[ $fieldName ];

        if (!is_int($fieldValue)) {
            throw new ExecutorProtocolException(
                sprintf('Executor diagnostic subject field `%s` must be an integer when present.', $fieldName),
            );
        }

        return $fieldValue;
    }

    public function toArray(): array
    {
        $data = [ 'type' => $this->kind->value ];
        $optionalFields = [
            'agent_name' => $this->agentName,
            'iteration_index' => $this->iterationIndex,
            'provider_name' => $this->providerName,
            'model_name' => $this->modelName,
            'attempt' => $this->attempt,
            'http_status' => $this->httpStatus,
            'tool_name' => $this->toolName,
            'server_name' => $this->serverName,
            'target_name' => $this->targetName,
            'operation' => $this->cacheOperation?->value,
            'requested_after' => $this->requestedAfter,
            'oldest_available' => $this->oldestAvailable,
            'actual_bytes' => $this->actualBytes,
            'maximum_bytes' => $this->maximumBytes,
        ];

        foreach ($optionalFields as $fieldName => $fieldValue) {
            if ($fieldValue !== null) {
                $data[ $fieldName ] = $fieldValue;
            }
        }

        return $data;
    }
}
