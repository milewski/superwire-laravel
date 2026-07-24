<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Data;

use Superwire\Laravel\Enums\DiagnosticRetryability;
use Superwire\Laravel\Enums\DiagnosticSeverity;
use Superwire\Laravel\Enums\ExecutorDiagnosticCode;
use Superwire\Laravel\Enums\ExecutorStage;
use Superwire\Laravel\Runtime\ExecutorProtocolException;
use ValueError;

final readonly class ExecutorDiagnostic
{
    public function __construct(
        public ExecutorDiagnosticCode $code,
        public ExecutorStage $stage,
        public DiagnosticSeverity $severity,
        public DiagnosticRetryability $retryability,
        public string $message,
        public ExecutorDiagnosticSubject $subject,
        public ?int $retryAfterMs = null,
        public ?self $cause = null,
    )
    {
    }

    public static function fromArray(array $data): self
    {
        $codeValue = self::requiredString($data, 'code');
        $stageValue = self::requiredString($data, 'stage');
        $severityValue = self::requiredString($data, 'severity');
        $retryabilityValue = self::requiredString($data, 'retryability');
        $message = self::requiredString($data, 'message');
        $subjectData = $data[ 'subject' ] ?? null;

        if (!is_array($subjectData)) {
            throw new ExecutorProtocolException('Executor diagnostic field `subject` must be a JSON object.');
        }

        try {
            $code = ExecutorDiagnosticCode::from($codeValue);
            $stage = ExecutorStage::from($stageValue);
            $severity = DiagnosticSeverity::from($severityValue);
            $retryability = DiagnosticRetryability::from($retryabilityValue);
        } catch (ValueError $exception) {
            throw new ExecutorProtocolException(
                sprintf('Executor diagnostic contains an unknown enum value: %s', $exception->getMessage()),
                previous: $exception,
            );
        }

        $retryAfterMs = null;

        if (array_key_exists('retry_after_ms', $data)) {
            $retryAfterMs = $data[ 'retry_after_ms' ];

            if (!is_int($retryAfterMs) || $retryAfterMs < 0) {
                throw new ExecutorProtocolException(
                    'Executor diagnostic field `retry_after_ms` must be a non-negative integer when present.',
                );
            }
        }

        $cause = null;

        if (array_key_exists('cause', $data)) {
            $causeData = $data[ 'cause' ];

            if (!is_array($causeData)) {
                throw new ExecutorProtocolException('Executor diagnostic field `cause` must be a JSON object when present.');
            }

            $cause = self::fromArray($causeData);
        }

        return new self(
            code: $code,
            stage: $stage,
            severity: $severity,
            retryability: $retryability,
            message: $message,
            subject: ExecutorDiagnosticSubject::fromArray($subjectData),
            retryAfterMs: $retryAfterMs,
            cause: $cause,
        );
    }

    private static function requiredString(array $data, string $fieldName): string
    {
        $fieldValue = $data[ $fieldName ] ?? null;

        if (!is_string($fieldValue)) {
            throw new ExecutorProtocolException(
                sprintf('Executor diagnostic field `%s` must be a string.', $fieldName),
            );
        }

        return $fieldValue;
    }

    public function toArray(): array
    {
        $data = [
            'code' => $this->code->value,
            'stage' => $this->stage->value,
            'severity' => $this->severity->value,
            'retryability' => $this->retryability->value,
            'message' => $this->message,
            'subject' => $this->subject->toArray(),
        ];

        if ($this->retryAfterMs !== null) {
            $data[ 'retry_after_ms' ] = $this->retryAfterMs;
        }

        if ($this->cause !== null) {
            $data[ 'cause' ] = $this->cause->toArray();
        }

        return $data;
    }
}
