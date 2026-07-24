<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;
use Superwire\Laravel\Data\ExecutorDiagnostic;
use Superwire\Laravel\Contracts\WorkflowExecutor;
use Superwire\Laravel\Enums\ExecutorEventKind;

class RemoteWorkflowExecutor implements WorkflowExecutor
{
    private readonly ExecutorRuntimeLimits $limits;

    public function __construct(
        private string $baseUrl,
        private int $timeout,
        ?ExecutorRuntimeLimits $limits = null,
    )
    {
        $this->limits = $limits ?? new ExecutorRuntimeLimits();
    }

    /**
     * @throws ConnectionException
     */
    public function execute(string $sourceBase64, array $input = [], array $secrets = [], ?string $cacheKey = null): WorkflowResult
    {
        $response = $this->jsonClient()->post("{$this->baseUrl}/execute", $this->payload($sourceBase64, $input, $secrets, $cacheKey));

        if ($response->failed()) {
            throw $this->executionFailureException($response, 'Workflow execution failed');
        }

        $responsePayload = $this->successfulResponsePayload($response, 'Workflow execution');

        if (!array_key_exists('output', $responsePayload)) {
            throw new RuntimeException('Workflow execution returned a malformed successful response.');
        }

        return new WorkflowResult(
            output: $responsePayload[ 'output' ],
            context: new WorkflowResultContext(
                inputCount: count($input),
                cacheKeyProvided: $this->hasCacheKey($cacheKey),
            ),
        );
    }

    /**
     * @throws ConnectionException
     */
    public function executeStream(string $sourceBase64, array $input = [], array $secrets = [], ?string $cacheKey = null): Generator
    {
        $response = $this->eventStreamClient()->withOptions([ 'stream' => true ])->post("{$this->baseUrl}/execute", $this->payload(
            $sourceBase64,
            $input,
            $secrets,
            $cacheKey,
        ));

        if ($response->failed()) {
            throw $this->executionFailureException($response, 'Workflow stream request failed');
        }

        $runIdentifier = $response->header('x-superwire-run-id');
        $contentType = $response->header('Content-Type');

        if (!is_string($runIdentifier) || trim($runIdentifier) === '') {
            throw $this->streamProtocolException('Workflow stream response is missing `x-superwire-run-id`.', null);
        }

        if (!is_string($contentType) || strtolower(trim(explode(';', $contentType, 2)[ 0 ])) !== 'text/event-stream') {
            throw $this->streamProtocolException('Workflow stream response has an invalid content type.', $runIdentifier);
        }

        $responseBody = $response->toPsrResponse()->getBody();

        try {
            yield from SseResponse::parse(
                $responseBody,
                runIdentifier: $runIdentifier,
                limits: $this->limits,
            );
        } catch (ExecutorProtocolException $exception) {
            throw $this->streamProtocolException($exception->getMessage(), $runIdentifier, $exception);
        } finally {
            $responseBody->close();
        }
    }

    /**
     * @throws ConnectionException
     */
    public function executeStreamToResult(string $sourceBase64, array $input = [], array $secrets = [], ?string $cacheKey = null): WorkflowResult
    {
        $history = new RetainedExecutorEventHistory($this->limits);
        $output = null;
        $terminalEvent = null;
        $runIdentifier = null;

        foreach ($this->executeStream($sourceBase64, $input, $secrets, $cacheKey) as $event) {
            $runIdentifier = $event->runIdentifier;

            if ($terminalEvent !== null) {
                throw new WorkflowExecutionException(
                    'Workflow stream emitted an event after its terminal event.',
                    runIdentifier: $runIdentifier,
                    eventKind: $event->kind,
                    eventIdentifier: $event->eventIdentifier,
                );
            }

            $history->observe($event);

            if ($event->kind === ExecutorEventKind::StreamGap) {
                throw $this->eventFailureException($event, 'Workflow stream lost event history');
            }

            if ($event->kind === ExecutorEventKind::WorkflowFailed
                || $event->kind === ExecutorEventKind::WorkflowCancelled) {
                throw $this->eventFailureException($event, 'Workflow execution failed');
            }

            if ($event->kind === ExecutorEventKind::WorkflowCompleted) {
                $output = $event->output();
                $terminalEvent = $event;
            }
        }

        if ($terminalEvent === null) {
            throw new WorkflowExecutionException(
                'Workflow stream ended before a terminal workflow event.',
                runIdentifier: $runIdentifier,
            );
        }

        $historyLimitFailure = $history->limitFailure();

        if ($historyLimitFailure !== null) {
            throw new WorkflowExecutionException(
                sprintf('%s The terminal `%s` event was observed.', $historyLimitFailure, $terminalEvent->kind->value),
                runIdentifier: $runIdentifier,
                eventKind: $terminalEvent->kind,
                eventIdentifier: $terminalEvent->eventIdentifier,
            );
        }

        if ($runIdentifier === null || $terminalEvent->eventIdentifier === null) {
            throw new WorkflowExecutionException(
                'Workflow stream terminal event is missing transport identity.',
                runIdentifier: $runIdentifier,
                eventKind: $terminalEvent->kind,
                eventIdentifier: $terminalEvent->eventIdentifier,
            );
        }

        return new WorkflowResult(
            output: $output,
            history: $history->entries(),
            context: new WorkflowResultContext(
                inputCount: count($input),
                cacheKeyProvided: $this->hasCacheKey($cacheKey),
                retainedHistoryEventCount: $history->count(),
            ),
            transportIdentity: new WorkflowTransportIdentity(
                runIdentifier: $runIdentifier,
                terminalEventIdentifier: $terminalEvent->eventIdentifier,
            ),
        );
    }

    /**
     * @throws ConnectionException
     */
    public function validate(string $sourceBase64, array $secrets = []): WorkflowValidationResult
    {
        $response = $this->client()->post("{$this->baseUrl}/validate", $this->validationPayload($sourceBase64, $secrets));

        if ($response->failed()) {
            throw $this->executionFailureException($response, 'Workflow validation failed');
        }

        $responsePayload = $this->successfulResponsePayload($response, 'Workflow validation');
        $valid = $responsePayload[ 'valid' ] ?? null;
        $details = $responsePayload[ 'details' ] ?? null;

        if (!is_bool($valid) || ($details !== null && !is_string($details))) {
            throw new RuntimeException('Workflow validation returned a malformed successful response.');
        }

        return new WorkflowValidationResult(
            valid: $valid,
            details: $details,
            context: [
                'secret_count' => count($secrets),
            ],
        );
    }

    /**
     * @throws ConnectionException
     */
    public function format(string $sourceBase64): WorkflowFormatResult
    {
        $response = $this->client()->post("{$this->baseUrl}/format", $this->sourcePayload($sourceBase64));

        if ($response->failed()) {
            throw $this->executionFailureException($response, 'Workflow formatting failed');
        }

        $responsePayload = $this->successfulResponsePayload($response, 'Workflow formatting');
        $valid = $responsePayload[ 'valid' ] ?? null;
        $formattedSource = $responsePayload[ 'formatted_workflow_source' ] ?? null;

        if (!is_bool($valid) || !is_string($formattedSource)) {
            throw new RuntimeException('Workflow formatting returned a malformed successful response.');
        }

        return new WorkflowFormatResult(
            valid: $valid,
            formattedSource: $formattedSource,
        );
    }

    private function client(): PendingRequest
    {
        return Http::timeout($this->timeout);
    }

    private function jsonClient(): PendingRequest
    {
        return $this->client()->acceptJson();
    }

    private function eventStreamClient(): PendingRequest
    {
        return $this->client()->accept('text/event-stream');
    }

    private function hasCacheKey(?string $cacheKey): bool
    {
        return $cacheKey !== null && trim($cacheKey) !== '';
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $sourceBase64, array $input, array $secrets, ?string $cacheKey = null): array
    {
        $payload = [
            'workflow_source_base64' => $sourceBase64,
            'input' => $input ?: (object) [],
            'secrets' => $secrets ?: (object) [],
        ];

        if ($cacheKey !== null && trim($cacheKey) !== '') {
            $payload[ 'options' ] = [ 'cache_key' => $cacheKey ];
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function sourcePayload(string $sourceBase64): array
    {
        return [
            'workflow_source_base64' => $sourceBase64,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validationPayload(string $sourceBase64, array $secrets): array
    {
        return [
            'workflow_source_base64' => $sourceBase64,
            'secrets' => $secrets ?: (object) [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function successfulResponsePayload(Response $response, string $operationDescription): array
    {
        try {
            $decodedResponse = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(
                sprintf('%s returned malformed JSON in a successful response: %s', $operationDescription, $exception->getMessage()),
                previous: $exception,
            );
        }

        if (!is_array($decodedResponse) || !str_starts_with(ltrim($response->body()), '{')) {
            throw new RuntimeException(sprintf('%s returned a successful response that was not a JSON object.', $operationDescription));
        }

        return $decodedResponse;
    }

    private function executionFailureException(Response $response, string $operationDescription): WorkflowExecutionException
    {
        try {
            $decodedResponse = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);

            if (!is_array($decodedResponse) || !str_starts_with(ltrim($response->body()), '{')) {
                throw new ExecutorProtocolException('Executor error response must be a JSON object.');
            }

            $errorPayload = $decodedResponse[ 'error' ] ?? null;

            if (!is_array($errorPayload)) {
                throw new ExecutorProtocolException('Executor error response requires an `error` diagnostic object.');
            }

            $diagnostic = ExecutorDiagnostic::fromArray($errorPayload);
        } catch (JsonException|ExecutorProtocolException $exception) {
            return new WorkflowExecutionException(
                sprintf(
                    '%s with status %d returned a malformed typed error envelope: %s',
                    $operationDescription,
                    $response->status(),
                    $exception->getMessage(),
                ),
                httpStatus: $response->status(),
                previous: $exception,
            );
        }

        $message = sprintf(
            '%s with status %d: %s',
            $operationDescription,
            $response->status(),
            $diagnostic->message,
        );

        return new WorkflowExecutionException(
            $this->formatMissingValueErrorMessage($message),
            diagnostic: $diagnostic,
            httpStatus: $response->status(),
        );
    }

    private function eventFailureException(ExecutorEvent $event, string $operationDescription): WorkflowExecutionException
    {
        $failureMessage = $event->diagnostic?->message ?? $event->message ?? 'workflow terminated without a diagnostic';

        return new WorkflowExecutionException(
            $this->formatMissingValueErrorMessage(sprintf('%s: %s', $operationDescription, $failureMessage)),
            diagnostic: $event->diagnostic,
            runIdentifier: $event->runIdentifier,
            eventKind: $event->kind,
            eventIdentifier: $event->eventIdentifier,
        );
    }

    private function streamProtocolException(
        string $message,
        ?string $runIdentifier,
        ?ExecutorProtocolException $previous = null,
    ): WorkflowExecutionException
    {
        return new WorkflowExecutionException(
            sprintf('Workflow stream protocol failure: %s', $message),
            runIdentifier: $runIdentifier,
            eventKind: $previous?->eventKind === null
                ? null
                : ExecutorEventKind::tryFrom($previous->eventKind),
            eventIdentifier: $previous?->eventIdentifier,
            previous: $previous,
        );
    }

    private function formatMissingValueErrorMessage(string $message): string
    {
        if (!$this->containsMissingRequiredValueError($message)) {
            return $message;
        }

        return sprintf(
            '%s This usually means a required workflow input, secret, or environment value was not provided. Check your ->inputs([...]) and ->secrets([...]) values.',
            $message,
        );
    }

    private function containsMissingRequiredValueError(string $message): bool
    {
        return preg_match('/(missing|required|not provided|undefined|not found|unknown).*(input|secret|env|environment|variable|key)|(input|secret|env|environment|variable|key).*(missing|required|not provided|undefined|not found|unknown)/i', $message) === 1;
    }
}
