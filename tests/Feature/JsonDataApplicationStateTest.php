<?php

namespace Folklore\JsonData\Tests\Feature;

use Folklore\JsonData\Console\JsonReferencesRewriteCommand;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataRegistry;
use Folklore\JsonData\Tests\Feature\Fixtures\HookingServiceProvider;
use Folklore\JsonData\Tests\Feature\Fixtures\Media;
use Folklore\JsonData\Tests\Feature\Fixtures\Offer;
use Folklore\JsonData\Tests\Feature\Fixtures\Prize;
use Illuminate\Container\Container;

/**
 * #56: the keys and hooks belong to the application. A test suite boots one per test, and a
 * package's provider sets its hooks in each: they don't accumulate from one to the next.
 */
class JsonDataApplicationStateTest extends JsonDataTestCase
{
    /**
     * A new application, with the given config, booted with the provider of a package that
     * sets keys and hooks.
     *
     * @param  array<string, mixed>  $config
     */
    private function bootApplication(array $config): void
    {
        $this->refreshApplication();
        foreach ($config as $key => $value) {
            $this->app['config']->set($key, $value);
        }
        $this->app->register(HookingServiceProvider::class);
    }

    private function registry(): JsonDataRegistry
    {
        return JsonData::registry();
    }

    public function test_a_new_application_starts_without_keys_or_hooks()
    {
        JsonData::enforceMap(['prize' => [Prize::class, 'handle']]);
        JsonReferencesRewriteCommand::discoverUsing(fn () => [Offer::class]);
        $this->assertNotSame([], JsonData::keys());

        $this->refreshApplication();

        $this->assertSame([], JsonData::keys());
        $this->assertFalse(JsonData::enforcesMap());
        $this->assertSame([], $this->registry()->declarers);
        $this->assertSame([], $this->registry()->syncers);
        $this->assertSame([], $this->registry()->firstUnwrappers);
        $this->assertNull($this->registry()->unwrapper);
        $this->assertSame([], JsonReferencesRewriteCommand::discoverers());
        $this->assertSame($this->app->make(JsonDataRegistry::class), $this->registry());
    }

    public function test_a_provider_booted_in_each_application_sets_its_hooks_once()
    {
        $this->bootApplication(['hooking.keys' => ['medias' => Media::class, 'media' => Media::class], 'hooking.declares' => false]);

        $this->assertSame(['medias', 'media'], array_keys(JsonData::keys()));
        $this->assertSame('medias', JsonData::keyFor(Media::class));
        $this->assertCount(1, $this->registry()->declarers);
        $this->assertSame([], JsonData::referencePaths(new Offer, 'meta'));

        // A second application, as the next test of a suite boots, with another order
        $this->bootApplication(['hooking.keys' => ['media' => Media::class, 'medias' => Media::class], 'hooking.declares' => true]);

        $this->assertSame(['media', 'medias'], array_keys(JsonData::keys()));
        $this->assertSame('media', JsonData::keyFor(Media::class));
        $this->assertCount(1, $this->registry()->declarers);
        $this->assertCount(1, $this->registry()->firstUnwrappers);
        $this->assertNotNull($this->registry()->unwrapper);
        $this->assertCount(1, $this->registry()->syncers);
        $this->assertCount(1, $this->registry()->syncedReaders);
        $this->assertCount(1, JsonReferencesRewriteCommand::discoverers());
        // The declarer of this application, which reads its config, is the one asked
        $this->assertSame(['logo'], JsonData::referencePaths(new Offer, 'meta')[0]['paths'] ?? null);
    }

    /**
     * A key mapped to another target in one application doesn't conflict with the next.
     */
    public function test_a_key_mapped_in_one_application_can_be_mapped_otherwise_in_the_next()
    {
        $this->bootApplication(['hooking.keys' => ['page' => Prize::class]]);
        $this->assertSame(Prize::class, JsonData::target('page')?->model);

        $this->bootApplication(['hooking.keys' => ['page' => Media::class]]);
        $this->assertSame(Media::class, JsonData::target('page')?->model);
    }

    public function test_flush_forgets_the_keys_and_hooks_of_the_application()
    {
        $this->app->register(HookingServiceProvider::class);
        JsonData::map(['prize' => [Prize::class, 'handle']]);

        JsonData::flush();

        $this->assertSame([], JsonData::keys());
        $this->assertSame([], $this->registry()->declarers);
        $this->assertSame([], JsonReferencesRewriteCommand::discoverers());
        $this->assertSame($this->app->make(JsonDataRegistry::class), $this->registry());
    }

    /**
     * Octane gives each request a clone of the application booted once by the worker, and
     * makes it the container's instance: the keys and hooks set at boot are there.
     */
    public function test_a_clone_of_the_booted_application_has_its_keys_and_hooks()
    {
        $this->bootApplication(['hooking.keys' => ['medias' => Media::class], 'hooking.declares' => true]);
        $booted = $this->registry();

        $request = clone $this->app;
        Container::setInstance($request);
        try {
            $this->assertSame($booted, $this->registry());
            $this->assertSame($booted, $request->make(JsonDataRegistry::class));
            $this->assertSame(['medias'], array_keys(JsonData::keys()));
            $this->assertCount(1, $this->registry()->declarers);
            $this->assertCount(1, $this->registry()->syncers);
            $this->assertCount(1, JsonReferencesRewriteCommand::discoverers());
            $this->assertSame(['logo'], JsonData::referencePaths(new Offer, 'meta')[0]['paths'] ?? null);
        } finally {
            Container::setInstance($this->app);
        }
    }
}
