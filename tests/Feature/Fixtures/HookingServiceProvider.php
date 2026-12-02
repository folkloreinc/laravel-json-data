<?php

namespace Folklore\JsonData\Tests\Feature\Fixtures;

use Folklore\JsonData\Console\JsonReferencesRewriteCommand;
use Folklore\JsonData\JsonData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

/**
 * A package that sets keys and hooks on every boot, as laravel-folklore's service provider
 * does: its keys and their order come from the config of the application.
 */
class HookingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $app = $this->app;

        /** @var array<string, mixed> $keys */
        $keys = $app['config']->get('hooking.keys', []);
        JsonData::map($keys);
        JsonData::declareUsing(fn (Model $model) => $model instanceof Offer && $app['config']->get('hooking.declares') ? ['references' => ['logo' => 'medias']] : null);
        JsonData::unwrapUsing(fn (object $value) => $value);
        JsonData::unwrapFirstUsing(fn (object $value) => $value instanceof Wrapper ? $value->model : $value);
        JsonData::syncUsing(fn () => false, fn () => null);
        JsonReferencesRewriteCommand::discoverUsing(fn () => [Offer::class]);
    }
}
