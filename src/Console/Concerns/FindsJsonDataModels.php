<?php

namespace Folklore\JsonData\Console\Concerns;

use Folklore\JsonData\Console\JsonReferencesRewriteCommand;
use Folklore\JsonData\JsonDataCast;
use Illuminate\Database\Eloquent\Model;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * The models that the package's commands look at: `--model`, or the models of app/Models
 * and of `JsonReferencesRewriteCommand::discoverUsing()` that cast a JSON attribute with
 * JsonDataCast. Among the discovered models, abstract classes and duplicates are skipped, and
 * so is a model that another discovered model extends on the same table.
 *
 * @internal
 */
trait FindsJsonDataModels
{
    /**
     * @return list<class-string<Model>>
     */
    protected function models(): array
    {
        $option = $this->option('model');
        $given = array_values(array_filter(is_array($option) ? $option : [], 'is_string'));
        if (count($given) === 0) {
            return $this->withoutExtendedModels(array_values(array_unique(
                array_filter($this->discoveredModels(), fn (string $class) => $this->isJsonDataModel($class)),
            )));
        }

        $models = [];
        foreach ($given as $class) {
            if ($this->isJsonDataModel($class)) {
                $models[] = $class;
            } else {
                $this->warn("[{$class}] is not a model with a JSON attribute cast with JsonDataCast: skipped.");
            }
        }

        return $models;
    }

    /**
     * @phpstan-assert-if-true class-string<Model> $class
     */
    protected function isJsonDataModel(string $class): bool
    {
        return is_subclass_of($class, Model::class)
            && ! (new ReflectionClass($class))->isAbstract()
            && $this->castsJsonData($class);
    }

    /**
     * @param  class-string<Model>  $class
     */
    protected function castsJsonData(string $class): bool
    {
        foreach ((new $class)->getCasts() as $cast) {
            if (is_a($cast, JsonDataCast::class, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Skips a discovered model when another discovered model extends it on the same table and
     * connection, such as a package's model that the site extends in app/Models: its rows are
     * read once, with the declarations of the subclass. Models that extend the same parent
     * on its table are all kept.
     *
     * @param  list<class-string<Model>>  $models
     * @return list<class-string<Model>>
     */
    protected function withoutExtendedModels(array $models): array
    {
        $tables = [];
        foreach ($models as $class) {
            $model = new $class;
            $tables[$class] = [$model->getConnection()->getName(), $model->getTable()];
        }

        $kept = [];
        foreach ($models as $class) {
            foreach ($models as $other) {
                if (is_subclass_of($other, $class) && $tables[$other] === $tables[$class]) {
                    $this->line("[{$class}] skipped: [{$other}] extends it on the same table [{$tables[$class][1]}].", null, 'v');

                    continue 2;
                }
            }
            $kept[] = $class;
        }

        return $kept;
    }

    /**
     * @return list<string>
     */
    protected function discoveredModels(): array
    {
        $classes = [];
        $directory = $this->laravel->basePath('app/Models');
        if (is_dir($directory)) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                    $relative = substr($file->getPathname(), strlen($directory) + 1, -4);
                    $classes[] = 'App\\Models\\'.str_replace('/', '\\', $relative);
                }
            }
        }
        foreach (JsonReferencesRewriteCommand::discoverers() as $discoverer) {
            foreach ($discoverer() as $class) {
                $classes[] = $class;
            }
        }

        return array_values(array_filter($classes, 'class_exists'));
    }
}
