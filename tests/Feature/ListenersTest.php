<?php

declare(strict_types=1);

use Cbox\StatamicTelemetry\Listeners\RecordStacheChange;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Statamic\Events\DuplicateIdRegenerated;
use Statamic\Events\EntryScheduleReached;
use Statamic\Events\GlideCacheCleared;
use Statamic\Events\GlideImageGenerated;
use Statamic\Events\GlobalVariablesSaved;
use Statamic\Events\ImpersonationStarted;
use Statamic\Events\SearchIndexUpdated;
use Statamic\Events\StacheCleared;
use Statamic\Events\StacheWarmed;
use Statamic\Events\StaticCacheCleared;
use Statamic\Events\SubmissionCreated;
use Statamic\Events\TwoFactorAuthenticationFailed;
use Statamic\Events\UserRegistered;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Form;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Search;
use Statamic\Facades\Stache;
use Statamic\Facades\User;

test('glide generations are counted per preset, ad-hoc manipulations grouped', function () {
    $fake = $this->fakeTelemetry();

    event(new GlideImageGenerated('img/hero.jpg', ['p' => 'thumbnail']));

    // Ad-hoc manipulations are unbounded in the wild — every width a
    // template asks for is another param set. They must all collapse into
    // the one "custom" bucket instead of becoming label values, so the
    // three below have to stay two series in total.
    event(new GlideImageGenerated('img/hero.jpg', ['w' => 100]));
    event(new GlideImageGenerated('img/hero.jpg', ['w' => 640, 'h' => 480]));
    event(new GlideImageGenerated('img/other.jpg', ['fit' => 'crop_focal']));

    $fake->recordedMetrics('statamic.glide.generations')
        ->assertLabelValues('preset', ['thumbnail', 'custom'])
        ->assertSeriesCount(2);
});

test('form submissions are counted per form', function () {
    $fake = $this->fakeTelemetry();

    $form = tap(Form::make('contact')->title('Contact'))->save();

    event(new SubmissionCreated($form->makeSubmission()));

    $fake->assertCounterIncremented('statamic.forms.submissions', ['form' => 'contact']);
});

test('content changes are counted by type and action', function () {
    $fake = $this->fakeTelemetry();

    // The generic class-name → type/action mechanism (entry publish-status
    // actions are covered in PublishStateTest).
    Collection::make('pages')->save();

    $fake->assertCounterIncremented('statamic.content.changes', ['type' => 'collection', 'action' => 'saved']);
});

test('search index updates are counted per index', function () {
    $fake = $this->fakeTelemetry();

    event(new SearchIndexUpdated(Search::index()));

    $fake->assertCounterIncremented('statamic.search.index_updates', ['index' => 'default']);
});

test('auth and security events are counted with bounded labels', function () {
    $fake = $this->fakeTelemetry();

    $user = tap(User::make()->email('auth@example.com'))->save();

    event(new UserRegistered($user));
    event(new TwoFactorAuthenticationFailed($user));
    event(new ImpersonationStarted($user, $user));

    // The vocabulary is the explicit map in RecordAuthEvent — three events
    // in, exactly three label values out. A fallback that labelled an
    // unmapped event by its class name would show up as a fourth.
    $fake->assertMetricLabelValues('statamic.auth.events', 'event', [
        'user_registered',
        'two_factor_failed',
        'impersonation_started',
    ]);
});

test('glide cache clears are counted by scope', function () {
    $fake = $this->fakeTelemetry();

    event(new GlideCacheCleared);

    $fake->assertCounterIncremented('statamic.glide.cache_clears', ['scope' => 'all']);
});

test('special content events map to explicit type and action', function () {
    $fake = $this->fakeTelemetry();

    Collection::make('pages')->save();

    // Statamic re-indexes search on this event, which needs the entry's id; a
    // scheduled entry is always a saved one.
    event(new EntryScheduleReached(Entry::make()->id('scheduled')->collection('pages')));
    event(new DuplicateIdRegenerated);
    event(new GlobalVariablesSaved(GlobalSet::make('footer')->makeLocalization('default')));

    $fake->assertCounterIncremented('statamic.content.changes', ['type' => 'entry', 'action' => 'schedule_reached']);
    $fake->assertCounterIncremented('statamic.content.changes', ['type' => 'duplicate_id', 'action' => 'regenerated']);
    $fake->assertCounterIncremented('statamic.content.changes', ['type' => 'global_variables', 'action' => 'saved']);
});

test('stache clears are counted', function () {
    $fake = $this->fakeTelemetry();

    event(new StacheCleared);

    $fake->assertCounterIncremented('statamic.stache.clears');
});

test('cache purges emit an annotation event per cache type', function () {
    $fake = $this->fakeTelemetry();

    event(new StacheCleared);
    event(new StaticCacheCleared);
    event(new GlideCacheCleared);

    $fake->assertEventEmitted('statamic.cache.purge', fn ($event) => $event->attributes['cache.type'] === 'stache');
    $fake->assertEventEmitted('statamic.cache.purge', fn ($event) => $event->attributes['cache.type'] === 'static');
    $fake->assertEventEmitted('statamic.cache.purge', fn ($event) => $event->attributes['cache.type'] === 'glide');

    expect($fake->recordedEvents('statamic.cache.purge'))->toHaveCount(3)
        ->and($fake->recordedEvents('statamic.cache.purge')[0]->attributes['cache.trigger'])->toBe('cli');
});

test('cache purge annotations respect their config toggle', function () {
    config()->set('statamic-telemetry.instrument.cache_purges', false);

    $fake = $this->fakeTelemetry();

    event(new StacheCleared);

    $fake->assertEventNotEmitted('statamic.cache.purge');
    $fake->assertCounterIncremented('statamic.stache.clears');
});

test('the current site becomes ambient context when a route matches', function () {
    $fake = $this->fakeTelemetry();

    $request = Request::create('/about');

    event(new RouteMatched(new Route(['GET'], '/about', []), $request));

    expect($fake->contextAttributes())->toHaveKey('statamic.site');
});

test('listeners respect their config toggles', function () {
    config()->set('statamic-telemetry.instrument.glide', false);

    $fake = $this->fakeTelemetry();

    event(new GlideImageGenerated('img/hero.jpg', ['p' => 'thumbnail']));

    $fake->assertCounterNotIncremented('statamic.glide.generations');
});

test('glide generations also emit a drillable child span with preset and path', function () {
    $fake = $this->fakeTelemetry();

    event(new GlideImageGenerated('img/hero.jpg', ['p' => 'thumbnail']));

    $fake->assertSpanRecorded(
        'statamic.glide.generate',
        fn ($span) => ($span->attributes()['statamic.glide.preset'] ?? null) === 'thumbnail'
            && ($span->attributes()['statamic.glide.path'] ?? null) === 'img/hero.jpg',
    );
});

test('form submissions also emit a drillable child span with the form handle', function () {
    $fake = $this->fakeTelemetry();

    $form = tap(Form::make('contact')->title('Contact'))->save();

    event(new SubmissionCreated($form->makeSubmission()));

    $fake->assertSpanRecorded(
        'statamic.forms.submit',
        fn ($span) => ($span->attributes()['statamic.form'] ?? null) === 'contact',
    );
});

test('content changes also emit a drillable child span with type and action', function () {
    $fake = $this->fakeTelemetry();

    // The span carries the audit record's detail: what the save did (a new
    // collection is "created"), not the counter's bounded label.
    Collection::make('pages')->save();

    $fake->assertSpanRecorded(
        'statamic.content.change',
        fn ($span) => ($span->attributes()['statamic.content.type'] ?? null) === 'collection'
            && ($span->attributes()['statamic.content.action'] ?? null) === 'created'
            && ($span->attributes()['statamic.content.handle'] ?? null) === 'pages',
    );
});

test('a disabled overlay emits neither counter nor span', function () {
    config()->set('statamic-telemetry.instrument.glide', false);
    $fake = $this->fakeTelemetry();

    event(new GlideImageGenerated('img/hero.jpg', ['p' => 'thumbnail']));

    $fake->assertSpanNotRecorded('statamic.glide.generate');
});

test('a stache warm records its build time in seconds, on its own second buckets', function () {
    // Stache keeps the last warm's timing in milliseconds.
    Stache::cacheStore()->forever('stache::timing', ['time' => 2400, 'date' => now()->timestamp]);
    // A host config published before 3.0 still has millisecond default buckets.
    config()->set('telemetry.default_buckets', [1, 5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000]);

    $fake = $this->fakeTelemetry();

    event(new StacheWarmed);

    $family = collect($fake->collect())->first(fn ($f) => $f->name() === 'statamic.stache.warm_duration');

    expect($fake->histogramSum('statamic.stache.warm_duration'))->toBe(2.4)
        ->and($family->definition->buckets)->toBe(RecordStacheChange::BUCKETS);
});
