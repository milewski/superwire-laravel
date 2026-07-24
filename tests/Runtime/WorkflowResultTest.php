<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Tests\Runtime;

use Superwire\Laravel\Runtime\WorkflowResult;
use Superwire\Laravel\Runtime\WorkflowResultContext;
use Superwire\Laravel\Runtime\WorkflowTransportIdentity;
use Superwire\Laravel\Tests\TestCase;

final class WorkflowResultTest extends TestCase
{
    private const string RUN_IDENTIFIER = '018f1f34-2b2a-7b77-a053-41dbd544eeb6';

    public function test_default_serialization_omits_sensitive_runtime_and_transport_data(): void
    {
        $result = self::resultWithRetainedHistory();
        $expectedSafeResult = [
            'output' => [ 'summary' => 'public output' ],
            'context' => [
                'input_count' => 1,
                'cache_key_provided' => true,
                'retained_history_event_count' => 1,
            ],
        ];

        $this->assertSame($expectedSafeResult, $result->toArray());
        $this->assertSame($expectedSafeResult, $result->jsonSerialize());

        $encodedResult = json_encode($result, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('sk-sensitive', $encodedResult);
        $this->assertStringNotContainsString('raw-tool-result', $encodedResult);
        $this->assertStringNotContainsString('tenant-sensitive-cache-key', $encodedResult);
        $this->assertStringNotContainsString(self::RUN_IDENTIFIER, $encodedResult);
        $this->assertStringNotContainsString('"history":', $encodedResult);
    }

    public function test_expanded_debug_export_requires_an_explicit_method_call(): void
    {
        $result = self::resultWithRetainedHistory();
        $debugExport = $result->toSensitiveDebugArray();
        $encodedDebugExport = json_encode($debugExport, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('history', $debugExport);
        $this->assertStringContainsString('argument_names', $encodedDebugExport);
        $this->assertStringContainsString('api_key', $encodedDebugExport);
        $this->assertStringContainsString('result_kind', $encodedDebugExport);
        $this->assertStringNotContainsString('sk-sensitive', $encodedDebugExport);
        $this->assertStringNotContainsString('raw-tool-result', $encodedDebugExport);
        $this->assertStringNotContainsString(self::RUN_IDENTIFIER, $encodedDebugExport);
        $this->assertSame(1, $result->retainedHistoryEventCount());
    }

    public function test_output_mapping_preserves_retained_history_and_typed_transport_identity(): void
    {
        $result = self::resultWithRetainedHistory();
        $mappedResult = $result->withOutput([ 'summary' => 'mapped output' ]);

        $this->assertSame([ 'summary' => 'mapped output' ], $mappedResult->output);
        $this->assertSame($result->toSensitiveDebugArray()[ 'history' ], $mappedResult->toSensitiveDebugArray()[ 'history' ]);
        $this->assertSame($result->context, $mappedResult->context);
        $this->assertSame($result->transportIdentity, $mappedResult->transportIdentity);
        $this->assertArrayNotHasKey('transport_identity', $mappedResult->toArray());
    }

    private static function resultWithRetainedHistory(): WorkflowResult
    {
        return new WorkflowResult(
            output: [ 'summary' => 'public output' ],
            history: [
                [
                    'kind' => 'tool_call_completed',
                    'timestamp_ms' => 1_750_000_000_000,
                    'data' => [
                        'tool_name' => 'publish',
                        'argument_names' => [ 'api_key' ],
                        'result_kind' => 'string',
                    ],
                ],
            ],
            context: new WorkflowResultContext(
                inputCount: 1,
                cacheKeyProvided: true,
                retainedHistoryEventCount: 1,
            ),
            transportIdentity: new WorkflowTransportIdentity(
                runIdentifier: self::RUN_IDENTIFIER,
                terminalEventIdentifier: 9,
            ),
        );
    }
}
