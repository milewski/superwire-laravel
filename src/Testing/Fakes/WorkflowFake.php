<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Testing\Fakes;

use Closure;
use Generator;
use PHPUnit\Framework\Assert;
use Superwire\Laravel\Contracts\WorkflowExecutor;
use Superwire\Laravel\Data\Events\WorkflowCompletedEvent;
use Superwire\Laravel\Data\Events\WorkflowStartedEvent;
use Superwire\Laravel\Enums\ExecutorEventKind;
use Superwire\Laravel\Runtime\ExecutorEvent;
use Superwire\Laravel\Runtime\ExecutorRuntimeLimits;
use Superwire\Laravel\Runtime\RetainedExecutorEventHistory;
use Superwire\Laravel\Runtime\WorkflowExecutionException;
use Superwire\Laravel\Runtime\WorkflowFormatResult;
use Superwire\Laravel\Runtime\WorkflowResult;
use Superwire\Laravel\Runtime\WorkflowResultContext;
use Superwire\Laravel\Runtime\WorkflowTransportIdentity;
use Superwire\Laravel\Runtime\WorkflowValidationResult;

class WorkflowFake implements WorkflowExecutor
{
    private const int TIMESTAMP_MS = 1_750_000_000_000;
    private const string RUN_IDENTIFIER = '018f1f34-2b2a-7b77-a053-41dbd544eeb6';

    private readonly ExecutorRuntimeLimits $limits;

    /**
     * @var array<string, Closure>
     */
    private array $fakes = [];

    private ?Closure $fakeCallback = null;

    /**
     * @var array<int, array{source: string, input: array, secrets: array, cache_key: ?string}>
     */
    private array $recorded = [];

    public function __construct(?ExecutorRuntimeLimits $limits = null)
    {
        $this->limits = $limits ?? new ExecutorRuntimeLimits();
    }

    /**
     * @param array<string, mixed>|Closure $output
     */
    public function stub(mixed $output): self
    {
        $this->fakeCallback = $output instanceof Closure
            ? $output
            : fn (): array => $output;

        return $this;
    }

    /**
     * @param array<string, mixed>|Closure $output
     */
    public function forFile(string $path, mixed $output): self
    {
        $this->fakes[ $path ] = $output instanceof Closure
            ? $output
            : fn (): array => $output;

        return $this;
    }

    public function execute(string $sourceBase64, array $input = [], array $secrets = [], ?string $cacheKey = null): WorkflowResult
    {
        $this->record($sourceBase64, $input, $secrets, $cacheKey);

        return new WorkflowResult(
            output: $this->resolveOutput($sourceBase64, $input, $secrets),
            context: $this->resultContext($input, $cacheKey),
        );
    }

    public function executeStream(string $sourceBase64, array $input = [], array $secrets = [], ?string $cacheKey = null): Generator
    {
        $this->record($sourceBase64, $input, $secrets, $cacheKey);

        $output = $this->resolveOutput($sourceBase64, $input, $secrets);

        yield new ExecutorEvent(
            kind: ExecutorEventKind::WorkflowStarted,
            timestampMs: self::TIMESTAMP_MS,
            agentName: null,
            message: null,
            event: new WorkflowStartedEvent(),
            runIdentifier: self::RUN_IDENTIFIER,
            eventIdentifier: 1,
        );

        yield new ExecutorEvent(
            kind: ExecutorEventKind::WorkflowCompleted,
            timestampMs: self::TIMESTAMP_MS + 1,
            agentName: null,
            message: null,
            event: new WorkflowCompletedEvent(output: $output, durationMs: 0),
            runIdentifier: self::RUN_IDENTIFIER,
            eventIdentifier: 2,
        );
    }

    public function executeStreamToResult(string $sourceBase64, array $input = [], array $secrets = [], ?string $cacheKey = null): WorkflowResult
    {
        $history = new RetainedExecutorEventHistory($this->limits);
        $output = null;
        $terminalEvent = null;

        foreach ($this->executeStream($sourceBase64, $input, $secrets, $cacheKey) as $event) {
            $history->observe($event);

            if ($event->kind === ExecutorEventKind::WorkflowCompleted) {
                $output = $event->output();
                $terminalEvent = $event;
            }
        }

        if ($terminalEvent === null
            || $terminalEvent->runIdentifier === null
            || $terminalEvent->eventIdentifier === null) {
            throw new \LogicException('Workflow fake did not produce a terminal event with transport identity.');
        }

        $historyLimitFailure = $history->limitFailure();

        if ($historyLimitFailure !== null) {
            throw new WorkflowExecutionException(
                sprintf('%s The terminal `%s` event was observed.', $historyLimitFailure, $terminalEvent->kind->value),
                runIdentifier: $terminalEvent->runIdentifier,
                eventKind: $terminalEvent->kind,
                eventIdentifier: $terminalEvent->eventIdentifier,
            );
        }

        return new WorkflowResult(
            output: $output,
            history: $history->entries(),
            context: $this->resultContext($input, $cacheKey, $history->count()),
            transportIdentity: new WorkflowTransportIdentity(
                runIdentifier: $terminalEvent->runIdentifier,
                terminalEventIdentifier: $terminalEvent->eventIdentifier,
            ),
        );
    }

    public function validate(string $sourceBase64, array $secrets = []): WorkflowValidationResult
    {
        $this->record($sourceBase64, [], $secrets);

        return new WorkflowValidationResult(
            valid: true,
            details: null,
            context: [
                'secret_count' => count($secrets),
            ],
        );
    }

    public function format(string $sourceBase64): WorkflowFormatResult
    {
        $this->record($sourceBase64, [], []);
        $decodedSource = base64_decode($sourceBase64, true);

        return new WorkflowFormatResult(
            valid: true,
            formattedSource: $decodedSource === false ? '' : $decodedSource,
        );
    }

    public function assertExecuted(int $count = -1): self
    {
        if ($count === -1) {

            Assert::assertNotEmpty($this->recorded, 'No workflow was executed.');

        } else {

            Assert::assertCount($count, $this->recorded, sprintf(
                'Expected %d workflow(s) to be executed, but %d were executed.',
                $count,
                count($this->recorded),
            ));

        }

        return $this;
    }

    public function assertNothingExecuted(): self
    {
        return $this->assertExecuted(0);
    }

    public function assertExecutedWith(array $input): self
    {
        Assert::assertNotEmpty($this->recorded, 'No workflow was executed.');

        $found = false;

        foreach ($this->recorded as $record) {

            if ($record[ 'input' ] === $input) {

                $found = true;
                break;

            }

        }

        Assert::assertTrue($found, sprintf(
            'No workflow was executed with input: %s',
            json_encode($input, JSON_THROW_ON_ERROR),
        ));

        return $this;
    }

    /**
     * @return array<int, array{source: string, input: array, secrets: array, cache_key: ?string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    public function executionCount(): int
    {
        return count($this->recorded);
    }

    private function resultContext(
        array $input,
        ?string $cacheKey,
        int $retainedHistoryEventCount = 0,
    ): WorkflowResultContext
    {
        return new WorkflowResultContext(
            inputCount: count($input),
            cacheKeyProvided: $cacheKey !== null && trim($cacheKey) !== '',
            retainedHistoryEventCount: $retainedHistoryEventCount,
        );
    }

    private function record(string $sourceBase64, array $input, array $secrets, ?string $cacheKey = null): void
    {
        $this->recorded[] = [
            'source' => $sourceBase64,
            'input' => $input,
            'secrets' => $secrets,
            'cache_key' => $cacheKey,
        ];
    }

    private function resolveOutput(string $sourceBase64, array $input, array $secrets): mixed
    {
        foreach ($this->fakes as $path => $callback) {

            if (base64_encode((string) file_get_contents($path)) === $sourceBase64) {
                return $callback($input, $secrets);
            }

        }

        if ($this->fakeCallback !== null) {
            return ($this->fakeCallback)($input, $secrets);
        }

        return null;
    }
}
