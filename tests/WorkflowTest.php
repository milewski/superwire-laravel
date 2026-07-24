<?php

declare(strict_types = 1);

namespace Superwire\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Superwire\Laravel\Enums\ExecutorEventKind;
use Superwire\Laravel\Runtime\ExecutorRuntimeLimits;
use Superwire\Laravel\Runtime\ExecutorProtocolException;
use Superwire\Laravel\Runtime\WorkflowExecutionException;
use Superwire\Laravel\Runtime\WorkflowResult;
use Superwire\Laravel\Testing\Fakes\WorkflowFake;
use Superwire\Laravel\Workflow;

final class WorkflowTest extends TestCase
{
    private const string RUN_IDENTIFIER = '018f1f34-2b2a-7b77-a053-41dbd544eeb6';

    public function test_it_uses_the_canonical_executor_url_by_default(): void
    {
        $this->assertSame('http://localhost:13703', config('superwire.executor.url'));
        $this->assertSame(1_048_576, config('superwire.executor.limits.maximum_sse_line_bytes'));
        $this->assertSame(2_097_152, config('superwire.executor.limits.maximum_sse_frame_bytes'));
        $this->assertSame(1_048_576, config('superwire.executor.limits.maximum_sse_data_bytes'));
        $this->assertSame(256, config('superwire.executor.limits.maximum_history_events'));
        $this->assertSame(2_097_152, config('superwire.executor.limits.maximum_history_bytes'));
        $this->assertSame(245_760, ExecutorRuntimeLimits::SERVER_MAXIMUM_SERIALIZED_PUBLIC_EVENT_BYTES);
        $this->assertLessThan(
            ExecutorRuntimeLimits::DEFAULT_MAXIMUM_SSE_LINE_BYTES,
            ExecutorRuntimeLimits::SERVER_MAXIMUM_SERIALIZED_PUBLIC_EVENT_BYTES,
        );
    }

    public function test_it_creates_workflow_from_file(): void
    {
        $path = $this->writeTemporaryWorkflow('workflow test { output: string }');

        $workflow = Workflow::fromFile($path);

        $this->assertSame($path, $workflow->filePath());
        $this->assertSame(base64_encode('workflow test { output: string }'), $workflow->sourceBase64());
    }

    public function test_it_throws_for_nonexistent_file(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Workflow::fromFile('/nonexistent/path/workflow.wire');
    }

    public function test_it_creates_workflow_from_source(): void
    {
        $source = 'workflow test { output: string }';
        $workflow = Workflow::fromSource($source);

        $this->assertSame('inline', $workflow->filePath());
        $this->assertSame(base64_encode($source), $workflow->sourceBase64());
    }

    public function test_it_sets_inputs_fluently(): void
    {
        $workflow = Workflow::fromSource('test')->inputs([ 'id' => 1, 'name' => 'test' ]);

        $this->assertSame(base64_encode('test'), $workflow->sourceBase64());
    }

    public function test_it_sets_secrets_fluently(): void
    {
        $workflow = Workflow::fromSource('test')->secrets([ 'api_key' => 'sk-test' ]);

        $this->assertSame(base64_encode('test'), $workflow->sourceBase64());
    }

    public function test_it_sets_cache_key_fluently(): void
    {
        $fake = Workflow::fake([ 'summary' => 'cached' ]);

        try {

            Workflow::fromSource('test')
                ->cacheKey('tenant-1:report-9')
                ->run();

        } finally {

            Workflow::restoreFake();

        }

        $this->assertSame('tenant-1:report-9', $fake->recorded()[0][ 'cache_key' ]);
    }

    public function test_it_executes_workflow_and_returns_result(): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response([
                'output' => [ 'summary' => 'Test', 'themes' => [] ],
            ]),
        ]);

        $result = Workflow::fromSource('test workflow')
            ->inputs([ 'project_id' => 1 ])
            ->secrets([ 'api_key' => 'test' ])
            ->run();

        $this->assertInstanceOf(WorkflowResult::class, $result);
        $this->assertSame([ 'summary' => 'Test', 'themes' => [] ], $result->output);
    }

    public function test_it_streams_workflow_events(): void
    {
        $sseBody = self::successfulEventStream();

        Http::fake([
            'localhost:13703/execute' => Http::response($sseBody, 200, [
                'Content-Type' => 'text/event-stream',
                'x-superwire-run-id' => self::RUN_IDENTIFIER,
            ]),
        ]);

        $events = iterator_to_array(
            Workflow::fromSource('test')->inputs([ 'id' => 1 ])->stream(),
        );

        $this->assertCount(2, $events);
        $this->assertSame('workflow_started', $events[ 0 ]->kind->value);
        $this->assertSame('workflow_completed', $events[ 1 ]->kind->value);
    }

    public function test_it_streams_to_result(): void
    {
        $sseBody = self::successfulEventStream();

        Http::fake([
            'localhost:13703/execute' => Http::response($sseBody, 200, [
                'Content-Type' => 'text/event-stream',
                'x-superwire-run-id' => self::RUN_IDENTIFIER,
            ]),
        ]);

        $result = Workflow::fromSource('test')
            ->inputs([ 'id' => 1 ])
            ->secrets([ 'key' => 'val' ])
            ->streamToResult();

        $this->assertInstanceOf(WorkflowResult::class, $result);
        $this->assertSame([ 'summary' => 'done' ], $result->output);
        $this->assertSame(2, $result->retainedHistoryEventCount());
        $this->assertCount(2, $result->toSensitiveDebugArray()[ 'history' ]);
        $this->assertSame(2, $result->transportIdentity?->terminalEventIdentifier);
        $this->assertArrayNotHasKey('history', $result->toArray());
        $this->assertArrayNotHasKey('transport_identity', $result->toArray());
    }

    public function test_published_stream_limits_configure_the_remote_executor(): void
    {
        config()->set('superwire.executor.limits.maximum_sse_line_bytes', 100);
        config()->set('superwire.executor.limits.maximum_sse_frame_bytes', 10_000);
        config()->set('superwire.executor.limits.maximum_sse_data_bytes', 10_000);
        $sseBody = self::successfulEventStream(str_repeat('large-output-', 30));

        Http::fake([
            'localhost:13703/execute' => Http::response($sseBody, 200, [
                'Content-Type' => 'text/event-stream',
                'x-superwire-run-id' => self::RUN_IDENTIFIER,
            ]),
        ]);

        try {
            Workflow::fromSource('test')->streamToResult();
            $this->fail('configured SSE line limit should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertStringContainsString('SSE line exceeded', $exception->getMessage());
            $this->assertSame(ExecutorEventKind::WorkflowCompleted, $exception->eventKind);
            $this->assertSame(2, $exception->eventIdentifier);
        }
    }

    public function test_workflow_fake_stream_result_matches_the_real_safe_contract(): void
    {
        $sseBody = self::successfulEventStream();

        Http::fake([
            'localhost:13703/execute' => Http::response($sseBody, 200, [
                'Content-Type' => 'text/event-stream',
                'x-superwire-run-id' => self::RUN_IDENTIFIER,
            ]),
        ]);

        $realResult = Workflow::fromSource('test')
            ->inputs([ 'id' => 1 ])
            ->secrets([ 'api_key' => 'sk-sensitive' ])
            ->cacheKey('tenant-sensitive-cache-key')
            ->streamToResult();
        $fake = Workflow::fake([ 'summary' => 'done' ]);

        try {
            $fakeResult = Workflow::fromSource('test')
                ->inputs([ 'id' => 1 ])
                ->secrets([ 'api_key' => 'sk-sensitive' ])
                ->cacheKey('tenant-sensitive-cache-key')
                ->streamToResult();
        } finally {
            Workflow::restoreFake();
        }

        $this->assertSame($realResult->toArray(), $fakeResult->toArray());
        $this->assertSame($realResult->retainedHistoryEventCount(), $fakeResult->retainedHistoryEventCount());
        $this->assertEquals($realResult->transportIdentity, $fakeResult->transportIdentity);
        $this->assertSame(
            array_column($realResult->toSensitiveDebugArray()[ 'history' ], 'kind'),
            array_column($fakeResult->toSensitiveDebugArray()[ 'history' ], 'kind'),
        );
        $this->assertSame(1, $fake->executionCount());
        $this->assertStringNotContainsString('sk-sensitive', json_encode($fakeResult, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('tenant-sensitive-cache-key', json_encode($fakeResult, JSON_THROW_ON_ERROR));
    }

    public function test_workflow_fake_reports_safe_serialization_failure_without_output_or_secret_values(): void
    {
        $secretSentinel = 'superwire-secret-sentinel';

        $fake = Workflow::fake([
            'secret' => $secretSentinel,
            'invalid_utf8' => "\xB1\x31",
        ]);

        try {
            Workflow::fromSource('test')->streamToResult();
            $this->fail('invalid UTF-8 output should fail safe retained history serialization');
        } catch (ExecutorProtocolException $exception) {
            $this->assertSame('Failed to safely serialize an executor event for retained history.', $exception->getMessage());
            $this->assertSame(ExecutorEventKind::WorkflowCompleted->value, $exception->eventKind);
            $this->assertSame(2, $exception->eventIdentifier);
            $this->assertStringNotContainsString($secretSentinel, $exception->getMessage());
            $this->assertStringNotContainsString('invalid_utf8', $exception->getMessage());
        } finally {
            Workflow::restoreFake();
        }

        $this->assertSame(1, $fake->executionCount());
    }

    public function test_workflow_fake_preserves_terminal_context_when_bounded_history_overflows(): void
    {
        $fake = new WorkflowFake(new ExecutorRuntimeLimits(
            maximumHistoryEvents: 1,
            maximumHistoryBytes: 1_000_000,
        ));
        Workflow::fake($fake->stub([ 'summary' => 'done' ]));

        try {
            Workflow::fromSource('test')->streamToResult();
            $this->fail('fake history overflow should throw');
        } catch (WorkflowExecutionException $exception) {
            $this->assertStringContainsString('1 events', $exception->getMessage());
            $this->assertStringContainsString('terminal `workflow_completed` event was observed', $exception->getMessage());
            $this->assertSame(ExecutorEventKind::WorkflowCompleted, $exception->eventKind);
            $this->assertSame(2, $exception->eventIdentifier);
            $this->assertSame(self::RUN_IDENTIFIER, $exception->runIdentifier);
            $this->assertSame(1, $fake->executionCount());
        } finally {
            Workflow::restoreFake();
        }
    }

    public function test_workflow_is_immutable(): void
    {
        $original = Workflow::fromSource('test');
        $withInputs = $original->inputs([ 'a' => 1 ]);
        $withSecrets = $original->secrets([ 'b' => 2 ]);

        $this->assertNotSame($original, $withInputs);
        $this->assertNotSame($original, $withSecrets);
        $this->assertNotSame($withInputs, $withSecrets);
    }

    public function test_it_throws_for_nonexistent_output_class(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Workflow::fromSource('test')->mapInto('NonExistentClass');
    }

    public function test_it_maps_output_into_class_with_from_method(): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response([
                'output' => [ 'summary' => 'Test', 'themes' => [ [ 'theme' => 'a', 'times' => 1 ] ] ],
            ]),
        ]);

        $result = Workflow::fromSource('test')
            ->mapInto(StubMappedOutput::class)
            ->run();

        $this->assertInstanceOf(StubMappedOutput::class, $result->output);
        $this->assertSame('Test', $result->output->summary);
    }

    public function test_it_maps_output_into_class_with_array_constructor(): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response([
                'output' => [ 'hello', 'world' ],
            ]),
        ]);

        $result = Workflow::fromSource('test')
            ->mapInto(StubFromArrayOutput::class)
            ->run();

        $this->assertInstanceOf(StubFromArrayOutput::class, $result->output);
        $this->assertSame('hello', $result->output->first);
        $this->assertSame('world', $result->output->second);
    }

    public function test_it_returns_raw_output_when_no_mapInto(): void
    {
        Http::fake([
            'localhost:13703/execute' => Http::response([
                'output' => [ 'summary' => 'raw' ],
            ]),
        ]);

        $result = Workflow::fromSource('test')->run();

        $this->assertSame([ 'summary' => 'raw' ], $result->output);
    }

    public function test_it_validates_workflow(): void
    {
        Http::fake([
            'localhost:13703/validate' => Http::response([
                'valid' => true,
            ]),
        ]);

        $result = Workflow::fromSource('test workflow')
            ->secrets([ 'api_key' => 'test' ])
            ->validate();

        $this->assertTrue($result->valid);
        $this->assertNull($result->details);
        $this->assertSame([ 'secret_count' => 1 ], $result->context);

        Http::assertSent(function (Request $request): bool {

            $payloadData = $request->data();

            return $request->url() === 'http://localhost:13703/validate'
                && isset($payloadData[ 'workflow_source_base64' ])
                && !array_key_exists('input', $payloadData)
                && $payloadData[ 'secrets' ] === [ 'api_key' => 'test' ];

        });
    }

    public function test_it_formats_workflow_during_validation(): void
    {
        Http::fake([
            'localhost:13703/format' => Http::response([
                'valid' => true,
                'formatted_workflow_source' => "output {\n  greeting: \"ok\"\n}",
            ]),
        ]);

        $result = Workflow::fromSource('output { greeting: "ok" }')->format();

        $this->assertTrue($result->valid);
        $this->assertSame("output {\n  greeting: \"ok\"\n}", $result->formattedSource);
    }

    private static function successfulEventStream(mixed $output = [ 'summary' => 'done' ]): string
    {
        $payloads = [
            [
                'kind' => ExecutorEventKind::WorkflowStarted->value,
                'timestamp_ms' => 1_750_000_000_000,
            ],
            [
                'kind' => ExecutorEventKind::WorkflowCompleted->value,
                'timestamp_ms' => 1_750_000_000_001,
                'data' => [
                    'output' => $output,
                    'duration_ms' => 1,
                ],
            ],
        ];

        $frames = [];

        foreach ($payloads as $payloadIndex => $payload) {
            $frames[] = implode("\n", [
                'id: ' . ($payloadIndex + 1),
                'event: ' . $payload[ 'kind' ],
                'data: ' . json_encode($payload, JSON_THROW_ON_ERROR),
                '',
                '',
            ]);
        }

        return implode('', $frames);
    }

}

final class StubMappedOutput
{
    public function __construct(
        public string $summary,
        public array $themes,
    )
    {
    }

    public static function from(array $data): self
    {
        return new self(
            summary: $data[ 'summary' ],
            themes: $data[ 'themes' ] ?? [],
        );
    }
}

final class StubFromArrayOutput
{
    public function __construct(
        public string $first,
        public string $second,
    )
    {
    }
}
