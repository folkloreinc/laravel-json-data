<?php

namespace Folklore\JsonData\Console;

use Closure;
use Folklore\JsonData\Console\Concerns\FindsJsonDataModels;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\JsonReference;
use Folklore\JsonData\JsonReferenceEntry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Rewrites the references of one key to another in the JSON attributes of models, such as
 * `medias://12` to `media://med_…`, or the references of a key whose identifiers are of
 * another column, such as `media://12` by id to `media://med_…` by uid
 * (docs/json-data.md, "Rewriting references").
 */
class JsonReferencesRewriteCommand extends Command
{
    use FindsJsonDataModels;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'json-data:rewrite-references
        {--from= : The key of the references to rewrite}
        {--to= : The key to write instead, mapped to the same model}
        {--from-column= : The column that the identifiers of --from are of, when it is not the one --from is mapped by (--from=media --from-column=id --to=media for media://12)}
        {--model=* : A model to rewrite; by default, the models of app/Models, and those added with discoverUsing(), that cast a JSON attribute with JsonDataCast}
        {--chunk=500 : How many rows to read at a time}
        {--dry-run : Report what would change, without writing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Rewrite the JSON references of one key to another';

    /**
     * Adds models to rewrite and to sync by default (`json-data:rewrite-references`,
     * `json-data:sync-references`), besides those of app/Models, such as the models of a
     * package. The callback runs when the command does, and returns model classes.
     *
     * @param  Closure(): iterable<class-string>  $models
     */
    public static function discoverUsing(Closure $models): void
    {
        JsonData::registry()->discoverers[] = $models;
    }

    /**
     * The callbacks of discoverUsing().
     *
     * @return list<Closure(): iterable<class-string>>
     *
     * @internal
     */
    public static function discoverers(): array
    {
        return JsonData::registry()->discoverers;
    }

    /**
     * Forgets the callbacks of discoverUsing(). A new application starts without them, and
     * `JsonData::flush()` forgets them too.
     *
     * @deprecated Use `JsonData::flush()`, or boot a new application.
     */
    public static function flushDiscoverers(): void
    {
        JsonData::registry()->discoverers = [];
    }

    public function handle(): int
    {
        $from = $this->option('from');
        $to = $this->option('to');
        $fromColumn = $this->option('from-column');
        $fromColumn = is_string($fromColumn) && $fromColumn !== '' ? $fromColumn : null;
        if (! is_string($from) || ! is_string($to) || $from === '' || $to === '' || ($from === $to && is_null($fromColumn))) {
            $this->error('Give two different keys (--from=medias --to=media), or the column that the identifiers of the key are of (--from=media --from-column=id --to=media).');

            return self::FAILURE;
        }
        $fromTarget = JsonData::target($from);
        $toTarget = JsonData::target($to);
        if (is_null($fromTarget) || is_null($toTarget)) {
            $this->error('Both keys must be mapped with JsonData::map(): '.implode(', ', array_filter([
                is_null($fromTarget) ? $from : null,
                is_null($toTarget) ? $to : null,
            ])).' is not.');

            return self::FAILURE;
        }
        if (! $fromTarget->accepts($toTarget->model) && ! $toTarget->accepts($fromTarget->model)) {
            $this->error("[{$from}] and [{$to}] are not mapped to the same model.");

            return self::FAILURE;
        }
        // The identifiers of `from` are read by its mapped column, or by --from-column
        $readTarget = is_null($fromColumn) ? $fromTarget : JsonReference::to($fromTarget->model)->by($fromColumn);
        if (! is_null($fromColumn)) {
            $model = new $fromTarget->model;
            if (! $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), $fromColumn)) {
                $this->error("[{$model->getTable()}] has no column [{$fromColumn}].");

                return self::FAILURE;
            }
            if ($from === $to && $readTarget->column() === $toTarget->column()) {
                $this->error("[{$to}] is mapped by [{$fromColumn}]: there is nothing to rewrite.");

                return self::FAILURE;
            }
        }

        // With --from-column, an identifier that is also a value of the column `from` is
        // mapped by, such as a handle made of digits, can't be told apart: it may be a
        // reference the application wrote, or rewritten by a previous run (#72)
        $mappedTarget = ! is_null($fromColumn) && $readTarget->column() !== $fromTarget->column() ? $fromTarget : null;

        $dryRun = (bool) $this->option('dry-run');
        $chunk = max(1, (int) $this->option('chunk'));
        $rows = [];
        $ambiguous = [];
        foreach ($this->models() as $class) {
            [$changed, $rewritten, $unresolved, $skipped, $ambiguousEntries] = $this->rewrite($class, $from, $readTarget, $to, $toTarget, $chunk, $dryRun, $mappedTarget);
            $rows[] = is_null($fromColumn)
                ? [$class, $changed, $rewritten, $unresolved + $skipped]
                : [$class, $changed, $rewritten, $unresolved, $skipped, count($ambiguousEntries)];
            array_push($ambiguous, ...$ambiguousEntries);
        }

        $headers = ['Model', $dryRun ? 'Rows to change' : 'Rows changed', 'References', 'Unresolved, left as they are'];
        if (! is_null($fromColumn)) {
            $headers[] = "Not of [{$fromColumn}], left as they are";
            $headers[] = 'Ambiguous, left as they are';
        }
        $this->table($headers, $rows);
        if (count($ambiguous) > 0 && ! is_null($mappedTarget)) {
            $this->warn("These references can be of [{$fromColumn}] or of [{$mappedTarget->column()}], which [{$from}] is mapped by, and were left as they are: rewrite them by hand.");
            $this->table(['Model', 'Row', 'Attribute', 'Path', 'Reference'], $ambiguous);
        }
        if ($dryRun) {
            $this->info('Dry run: nothing was written.');
        }

        return self::SUCCESS;
    }

    /**
     * Rewrites the references of one model class, in chunks, without model events, and
     * without changing anything else of a row: its `updated_at`, or its empty objects. The
     * identifiers of `from` are read by the column of `$fromTarget`; those that can't be
     * of it, such as a uid where it is an integer key, are skipped. Those that are also
     * values of the column of `$mappedTarget`, when given, are ambiguous and left as they are.
     *
     * @param  class-string<Model>  $class
     * @return array{int, int, int, int, list<array{class-string<Model>, string, string, string, string}>} The rows changed, the references rewritten, unresolved and skipped, and the ambiguous ones.
     */
    protected function rewrite(string $class, string $from, JsonReference $fromTarget, string $to, JsonReference $toTarget, int $chunk, bool $dryRun, ?JsonReference $mappedTarget = null): array
    {
        $changed = 0;
        $rewritten = 0;
        $unresolved = 0;
        $skipped = 0;
        $ambiguous = [];

        (new $class)->newQueryWithoutScopes()->chunkById($chunk, function (Collection $models) use (
            $from,
            $fromTarget,
            $to,
            $toTarget,
            $dryRun,
            $mappedTarget,
            $class,
            &$changed,
            &$rewritten,
            &$unresolved,
            &$skipped,
            &$ambiguous
        ) {
            /** @var array<int, array{Model, list<JsonReferenceEntry>}> $owners */
            $owners = [];
            $identifiers = [];
            foreach ($models as $model) {
                $entries = [];
                foreach (JsonDataCast::references($model) as $entry) {
                    if ($entry->key !== $from) {
                        continue;
                    }
                    if (! $fromTarget->canIdentify($entry->identifier)) {
                        $skipped++;

                        continue;
                    }
                    $entries[] = $entry;
                }
                if (count($entries) > 0) {
                    $owners[] = [$model, $entries];
                    array_push($identifiers, ...array_map(fn (JsonReferenceEntry $entry) => $entry->identifier, $entries));
                }
            }
            if (count($owners) === 0) {
                return;
            }

            $identifiers = array_values(array_unique($identifiers));
            $existing = is_null($mappedTarget) ? [] : $this->existing($identifiers, $mappedTarget);
            $converted = $this->convert(array_values(array_diff($identifiers, array_keys($existing))), $fromTarget, $toTarget);

            foreach ($owners as [$model, $entries]) {
                $values = [];
                foreach ($entries as $entry) {
                    $attribute = (string) $entry->attribute;
                    if (isset($existing[$entry->identifier])) {
                        $key = $model->getKey();
                        $ambiguous[] = [$class, is_scalar($key) ? (string) $key : '', $attribute, (string) $entry->path, (string) $entry];

                        continue;
                    }
                    if (! isset($converted[$entry->identifier])) {
                        $unresolved++;

                        continue;
                    }
                    if (! array_key_exists($attribute, $values)) {
                        // Decoded into objects, so that the empty objects of the column stay
                        // objects (#71)
                        $raw = $model->getAttributes()[$attribute] ?? null;
                        $values[$attribute] = is_string($raw) ? json_decode($raw) : null;
                    }
                    data_set($values[$attribute], (string) $entry->path, $to.'://'.$converted[$entry->identifier]);
                    $rewritten++;
                }
                if (count($values) === 0) {
                    continue;
                }
                $changed++;
                if (! $dryRun) {
                    // With the query builder, which doesn't touch `updated_at` (#71)
                    $model->newQueryWithoutScopes()->whereKey($model->getKey())->toBase()->update(array_map(
                        fn (mixed $value) => json_encode($value, JSON_THROW_ON_ERROR),
                        $values,
                    ));
                }
            }
        });

        return [$changed, $rewritten, $unresolved, $skipped, $ambiguous];
    }

    /**
     * The identifiers that are values of the target's column, as keys.
     *
     * @param  list<string>  $identifiers
     * @return array<string, true>
     */
    protected function existing(array $identifiers, JsonReference $target): array
    {
        $identifiers = array_values(array_filter($identifiers, fn (string $identifier) => $target->canIdentify($identifier)));
        if (count($identifiers) === 0) {
            return [];
        }
        $model = new $target->model;
        $existing = [];
        foreach ($model->newQueryWithoutScopes()->whereIn($target->column(), $identifiers)->get() as $found) {
            $identifier = $target->identifierOf($found);
            if (! is_null($identifier)) {
                $existing[$identifier] = true;
            }
        }

        return $existing;
    }

    /**
     * The identifiers of the `to` key for those of the `from` key, read from the model in
     * one query. Identifiers of models that don't exist are left out.
     *
     * @param  list<string>  $identifiers
     * @return array<string, string>
     */
    protected function convert(array $identifiers, JsonReference $fromTarget, JsonReference $toTarget): array
    {
        $model = new $toTarget->model;
        $converted = [];
        foreach ($model->newQueryWithoutScopes()->whereIn($fromTarget->column(), $identifiers)->get() as $found) {
            $fromIdentifier = $fromTarget->identifierOf($found);
            $toIdentifier = $toTarget->identifierOf($found);
            if (! is_null($fromIdentifier) && ! is_null($toIdentifier)) {
                $converted[$fromIdentifier] = $toIdentifier;
            }
        }

        return $converted;
    }
}
