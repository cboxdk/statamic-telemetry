<?php

declare(strict_types=1);

namespace Cbox\StatamicTelemetry\Tests\Integration\Mcp;

use Cbox\StatamicTelemetry\Tests\TestCase;
use Cbox\Telemetry\Facades\Telemetry;
use Cbox\Telemetry\Tracing\SpanStatus;
use Cboxdk\StatamicMcp\Mcp\Tools\BaseRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\EntriesRouter;
use Cboxdk\StatamicMcp\ServiceProvider;
use Illuminate\Support\Facades\File;
use Laravel\Mcp\Server\McpServiceProvider;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

/** The adapter against statamic-mcp's own tools, not hand-built events. */
final class BuiltInToolTelemetryTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        $providers = parent::getPackageProviders($app);
        if (class_exists(ServiceProvider::class)) {
            $providers[] = McpServiceProvider::class;
            $providers[] = ServiceProvider::class;
        }

        return $providers;
    }

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('statamic-telemetry.instrument.mcp', true);
        $app['config']->set('statamic-telemetry.mcp.flush_stdio', false);
        $app['config']->set('statamic.mcp.profiles.stdio', 'operator');
        $app['config']->set('statamic.mcp.storage.operations_path', sys_get_temp_dir().'/mcp-telemetry-builtin-'.bin2hex(random_bytes(8)));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(config('statamic.mcp.storage.operations_path'));
        parent::tearDown();
    }

    public function test_a_built_in_write_and_its_idempotent_replay_are_observed_without_content(): void
    {
        if (! class_exists(EntriesRouter::class) || ! method_exists(BaseRouter::class, 'currentResourceVersion')) {
            $this->markTestSkipped('This statamic-mcp does not emit lifecycle events from built-in tools.');
        }
        $fake = $this->fakeTelemetry();
        Collection::make('pages')->save();
        // Keep the blueprint in the disposable fixture tree, not Testbench's app.
        Blueprint::setDirectory($this->fakeStacheDirectory.'/blueprints');
        Blueprint::make('pages')->setNamespace('collections.pages')->setContents(['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text']],
        ]])->save();
        Entry::make()->id('draft')->collection('pages')->slug('draft')->published(false)->data(['title' => 'Private before'])->save();
        $call = ['action' => 'update', 'collection' => 'pages', 'id' => 'draft',
            'data' => ['title' => 'Private after'], 'idempotency_key' => 'telemetry-key-0001'];

        $this->assertTrue((new EntriesRouter)->execute($call)['success']);
        $this->assertTrue((new EntriesRouter)->execute($call)['success']);

        $spans = $fake->recordedSpans('statamic.mcp.execute');
        $this->assertCount(1, $spans);
        $this->assertSame('statamic-mcp/entries/update', $spans[0]->attributes()['mcp.action']);
        $this->assertSame('committed', $spans[0]->attributes()['mcp.effects']);
        $this->assertSame(SpanStatus::Ok, $spans[0]->status());
        $labels = ['action' => 'statamic-mcp/entries/update', 'transport' => 'stdio'];
        $this->assertSame(1.0, $fake->counterValue('statamic.mcp.calls', $labels + ['outcome' => 'completed', 'effects' => 'committed']));
        $this->assertSame(1.0, $fake->counterValue('statamic.mcp.calls', $labels + ['outcome' => 'replayed', 'effects' => 'none']));
        // Content spans are the content instrumentation's own business; MCP spans carry no content.
        $mcp = array_filter($fake->recordedSpans(), fn ($span) => str_starts_with($span->name, 'statamic.mcp.'));
        $this->assertCount(2, $mcp);
        $this->assertStringNotContainsString('Private', json_encode(array_map(fn ($span) => $span->attributes(), $mcp)));
        $this->assertNull(Telemetry::tracer()->currentSpan());
    }
}
