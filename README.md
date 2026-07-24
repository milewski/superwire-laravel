# Superwire Laravel

Laravel execution client and testing fake for Superwire workflows.

## Workflow result boundaries

`WorkflowResult::toArray()` and ordinary JSON serialization return exactly two top-level fields:

- `output`: the final workflow output;
- `context`: non-sensitive execution metadata containing `input_count`, `cache_key_provided`, and `retained_history_event_count`.

The context contains counts and presence flags only. It never contains submitted input or secrets, the cache-key value, retained event history, the executor run identifier, or SSE event identifiers. The `output` remains application-owned data and may itself be sensitive, so classify it before logging or returning it from an API.

A completed streamed result exposes reconnect/audit identity through the typed, non-serialized `$result->transportIdentity` property. Its `runIdentifier` and `terminalEventIdentifier` are omitted from both ordinary serialization and `$result->toSensitiveDebugArray()`.

Retained history is available only through the explicitly named `$result->toSensitiveDebugArray()` method, which returns `output`, the safe `context`, and bounded public event history. The history contains the executor's public projection—event kinds, timestamps, names, durations, diagnostics, and result-shape metadata such as `argument_names`, `result_kind`, and `item_count` where applicable. Raw provider prompts or responses, tool/MCP argument values or results, schemas, headers, secrets, and run capabilities are projected out before Laravel receives an event; sensitive raw payloads cannot be recovered from this history.

The debug export still requires protected local handling because application output, diagnostic messages, filenames, operation names, and other public metadata may be sensitive in the application's domain. Do not log, queue, or expose it to an untrusted client.

`WorkflowFake::executeStreamToResult()` consumes one deterministic fake stream and returns the same serialization shape, bounded public history contract, safe context, and typed non-serialized transport identity as the remote executor.

## Stream resource limits

The client fails closed when an SSE or retained-history limit is exceeded. It never silently truncates an event or returns a successful result after losing history. A retained-history overflow is reported only after the workflow terminal event is observed, and the resulting `WorkflowExecutionException` carries the run identifier, terminal event kind, and terminal event identifier.

Configure limits with environment variables:

| Variable | Default | Purpose |
| --- | ---: | --- |
| `SUPERWIRE_MAXIMUM_SSE_LINE_BYTES` | 1,048,576 | Maximum bytes in one SSE line |
| `SUPERWIRE_MAXIMUM_SSE_FRAME_BYTES` | 2,097,152 | Maximum bytes in one SSE frame |
| `SUPERWIRE_MAXIMUM_SSE_DATA_BYTES` | 1,048,576 | Maximum buffered multiline `data` bytes |
| `SUPERWIRE_MAXIMUM_HISTORY_EVENTS` | 256 | Maximum retained events for explicit sensitive debugging |
| `SUPERWIRE_MAXIMUM_HISTORY_BYTES` | 2,097,152 | Maximum encoded retained-history bytes |

Oversized or malformed SSE input raises a contextual `ExecutorProtocolException`, wrapped as a `WorkflowExecutionException` by the remote executor. Lower limits only after accounting for the largest legitimate workflow output and executor event payloads.
