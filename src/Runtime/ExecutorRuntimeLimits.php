<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Runtime;

use InvalidArgumentException;

final readonly class ExecutorRuntimeLimits
{
    public const int SERVER_MAXIMUM_SERIALIZED_PUBLIC_EVENT_BYTES = 245_760;
    public const int DEFAULT_MAXIMUM_SSE_LINE_BYTES = 1_048_576;
    public const int DEFAULT_MAXIMUM_SSE_FRAME_BYTES = 2_097_152;
    public const int DEFAULT_MAXIMUM_SSE_DATA_BYTES = 1_048_576;
    public const int DEFAULT_MAXIMUM_HISTORY_EVENTS = 256;
    public const int DEFAULT_MAXIMUM_HISTORY_BYTES = 2_097_152;

    public function __construct(
        public int $maximumSseLineBytes = self::DEFAULT_MAXIMUM_SSE_LINE_BYTES,
        public int $maximumSseFrameBytes = self::DEFAULT_MAXIMUM_SSE_FRAME_BYTES,
        public int $maximumSseDataBytes = self::DEFAULT_MAXIMUM_SSE_DATA_BYTES,
        public int $maximumHistoryEvents = self::DEFAULT_MAXIMUM_HISTORY_EVENTS,
        public int $maximumHistoryBytes = self::DEFAULT_MAXIMUM_HISTORY_BYTES,
    )
    {
        $configuredLimits = [
            'maximumSseLineBytes' => $this->maximumSseLineBytes,
            'maximumSseFrameBytes' => $this->maximumSseFrameBytes,
            'maximumSseDataBytes' => $this->maximumSseDataBytes,
            'maximumHistoryEvents' => $this->maximumHistoryEvents,
            'maximumHistoryBytes' => $this->maximumHistoryBytes,
        ];

        foreach ($configuredLimits as $limitName => $limitValue) {
            if ($limitValue < 1) {
                throw new InvalidArgumentException(sprintf('Executor runtime limit `%s` must be greater than zero.', $limitName));
            }
        }
    }
}
