<?php

declare(strict_types = 1);

return [
    'executor' => [
        'url' => env('SUPERWIRE_EXECUTOR_URL', 'http://localhost:13703'),
        'timeout' => env('SUPERWIRE_EXECUTOR_TIMEOUT', 300),
        'limits' => [
            'maximum_sse_line_bytes' => env('SUPERWIRE_MAXIMUM_SSE_LINE_BYTES', 1_048_576),
            'maximum_sse_frame_bytes' => env('SUPERWIRE_MAXIMUM_SSE_FRAME_BYTES', 2_097_152),
            'maximum_sse_data_bytes' => env('SUPERWIRE_MAXIMUM_SSE_DATA_BYTES', 1_048_576),
            'maximum_history_events' => env('SUPERWIRE_MAXIMUM_HISTORY_EVENTS', 256),
            'maximum_history_bytes' => env('SUPERWIRE_MAXIMUM_HISTORY_BYTES', 2_097_152),
        ],
    ],
];
