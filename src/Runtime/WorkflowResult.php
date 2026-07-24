<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

final readonly class WorkflowResult implements Arrayable, JsonSerializable
{
    public WorkflowResultContext $context;

    /**
     * @var list<array<string, mixed>>
     */
    private array $retainedHistory;

    /**
     * @param list<array<string, mixed>> $history
     */
    public function __construct(
        public mixed $output,
        array $history = [],
        ?WorkflowResultContext $context = null,
        public ?WorkflowTransportIdentity $transportIdentity = null,
    )
    {
        $this->retainedHistory = $history;
        $this->context = $context ?? new WorkflowResultContext(
            retainedHistoryEventCount: count($history),
        );
    }

    /**
     * Retained public event history and replay-capability transport identity are intentionally omitted.
     * Workflow output remains application data and callers must classify it before logging or exposure.
     */
    public function toArray(): array
    {
        return [
            'output' => $this->output,
            'context' => $this->context->toArray(),
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Explicit expanded-result opt-in for protected local debugging only.
     * Workflow output remains application data and must be classified before logging or exposure.
     */
    public function toSensitiveDebugArray(): array
    {
        return [
            'output' => $this->output,
            'history' => $this->retainedHistory,
            'context' => $this->context->toArray(),
        ];
    }

    public function retainedHistoryEventCount(): int
    {
        return count($this->retainedHistory);
    }

    public function withOutput(mixed $output): self
    {
        return new self(
            output: $output,
            history: $this->retainedHistory,
            context: $this->context,
            transportIdentity: $this->transportIdentity,
        );
    }
}
