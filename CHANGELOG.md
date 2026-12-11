# Changelog

All notable changes to `folklore/laravel-json-data` are documented in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

The package is released in pre-releases, tagged `v1.0.0-alpha.N`, then `beta.N` and `rc.N`. Until the release candidate, an alpha can break the previous one: each alpha lists its breaking changes since the previous one under **Breaking changes**.

## [Unreleased]

## [1.0.0-alpha.14] - 2026-12-11

### Changed

- Reading, loading, syncing and assigning a JSON attribute match its paths faster, with the same results. Each declared pattern filters every path of the value with one call to `preg_grep()`, instead of one `preg_match()` per path and pattern; a read matches every pattern against the paths that one of them matches, instead of every path twice; and the class that a relation accepts is found once per read or assignment, instead of building the relation for each reference. On a page of 20 blocks (about 1,300 paths, 12 patterns), the first read of `data` takes 1.7 ms instead of 5.6 ms, and `JsonData::load()` 1.3 ms instead of 2.6 ms. `composer bench` runs the benchmark ([#86](https://github.com/folkloreinc/laravel-json-data/issues/86)).

## [1.0.0-alpha.13] - 2026-12-08

### Fixed

- Every read of a JSON attribute resolved its whole value again: the value was decoded, its paths flattened and every declared pattern matched, even when nothing changed, because Laravel keeps the result of a class cast only when it is an object. A page with blocks paid about 60 ms per read of `$page->data`. The resolved value is memoized per model and attribute now, and resolved again when an attribute or a loaded relation of the model changes, when it is saved, and when its references are loaded or synced. A declaration with a getter is still resolved on every read ([#86](https://github.com/folkloreinc/laravel-json-data/issues/86), [docs](docs/json-data.md#memoization)).

## [1.0.0-alpha.12] - 2026-12-04

### Breaking changes

- **A model at a path that declares no reference is refused.** Assigning a JSON attribute a value that holds a model, or a value that the unwrappers turn into one, at a path where no reference is declared now throws `InvalidJsonData` with its path, instead of storing the model's whole array in the column. Such values were saved silently before: a model in a union's object without a discriminator, or with one that isn't a variant (since #50), under an `any()` node, or at a key that the declarations don't match ([#60](https://github.com/folkloreinc/laravel-json-data/issues/60), [docs](docs/json-data.md#when-a-value-is-assigned)).
- **A reference under a key with a dot or a star is refused.** A path joins keys with dots, so a reference path can't address a value under a key such as `example.com` or `*`, in a map keyed by domain for instance. Assigning such a value at a reference path now throws `InvalidJsonData` with its path. It was ignored before: not resolved, synced or listed, and a model there was stored as its whole array. Under `**`, only the keys before it are checked ([#59](https://github.com/folkloreinc/laravel-json-data/issues/59), [docs](docs/json-data.md#paths)).
- **A reference rule refuses a list or a boolean, and a value that can't be prepared refuses a save that validates.** `Json::rules()` and `validatesOnSave()` accepted any value at a reference path: a list, which the cast stores as it is, or a boolean is now refused. On an attribute that `validatesOnSave()`, a value that its handler can't prepare, such as an identifier that doesn't resolve, now throws a `ValidationException` at its path, instead of being written as `null`, even on a `required()` node; the values stay pending ([#61](https://github.com/folkloreinc/laravel-json-data/issues/61), [docs](docs/json-data.md#validating-on-save)).
- **`JsonDataCast::syncRelations()` returns a `SyncPlan` by relation instead of an array.** `$plan['ids']` becomes `$plan->ids`, `$plan['changed']` `$plan->changed`, and `$plan['relation']['sync']`, of which only a callable mattered, `$plan->sync` (`false` when a `sync` callable syncs the relation). The declaration's options and `current` are no longer given ([#57](https://github.com/folkloreinc/laravel-json-data/issues/57), [decisions/0025](docs/decisions/0025-jsondatacast-public-surface.md), [docs](docs/json-data.md#planning-a-sync)).
- **`JsonDataCast` supports only `get()`, `set()`, `syncRelations()` and its deprecated 1.x members.** Every other member is `@internal`, the protected ones included. `getValueWithUnresolvedReferences()` is `@internal` without a deprecation: use `JsonData::withUnresolvedReferences()`. `stored()`, `storedWithPending()`, `load()` and `references()` on the cast are `@internal`: use those of `JsonData`, with `withPending: true` for `storedWithPending()` ([#57](https://github.com/folkloreinc/laravel-json-data/issues/57), [decisions/0025](docs/decisions/0025-jsondatacast-public-surface.md)).

### Added

- `CachesJsonDataSchema`: a model gives a key for the schema of each JSON attribute (`jsonDataSchemaKey()`), and the models of its class that give the same key share one schema, built and compiled once per application instead of once per model. Loading 20 rows with a schema rich in unions built it 20 times, and builds it once. The normalized declarations of a schema are memoized with its compilation, instead of being normalized again on every read and write ([#63](https://github.com/folkloreinc/laravel-json-data/issues/63), [docs](docs/json-data.md#schema)).
- `Folklore\JsonData\PathPattern`: the public matcher of declared paths, with their conditions. `PathPattern::matching($patterns, $data)` gives the paths of the data that the patterns match, as the cast matches them, and `matches()` tells for one path. It replaces the `@internal` `Support\Paths` for code that walks the references of a value itself ([#58](https://github.com/folkloreinc/laravel-json-data/issues/58), [decisions/0024](docs/decisions/0024-union-conditions-beside-paths.md), [docs](docs/json-data.md#conditions)).
- `JsonData::referencePaths()` gives each entry's `patterns`: each path with the conditions it applies under (`when`), as data that `PathPattern` reads. `paths` stay the plain patterns, as in alpha.11 ([#58](https://github.com/folkloreinc/laravel-json-data/issues/58), [docs](docs/json-data.md#reading-the-declared-paths)).
- The `when` option of a declaration: the conditions a reference path applies under, such as the variant of a union, as `['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]`. A schema writes it for the references of a union's variants, and the declarations hook can give it. A condition that can't apply, such as one at a pattern under `**`, is refused with `InvalidJsonData` ([#58](https://github.com/folkloreinc/laravel-json-data/issues/58), [docs](docs/json-data.md#conditions)).
- `validatesOnSave()` on the root of a schema: the attribute's stored value is validated against the schema when the model is saved, before its pending references are prepared, whatever code saves it. A refused value throws Laravel's `ValidationException`, with errors keyed by the attribute and the stored path (`data.blocks.1.body`). It uses the rules of `Json::rules()` on stored paths, where `required()` is always required and references are checked for their form without being resolved ([#16](https://github.com/folkloreinc/laravel-json-data/issues/16), [decisions/0023](docs/decisions/0023-validating-on-save.md), [docs](docs/json-data.md#validating-on-save)).
- `Folklore\JsonData\Contracts\LooksUpReferencesTogether`, an optional interface of reference handlers: `lookingUpTogether($values, $context, $prepare)` keeps the pending values of a key while the cast prepares them, so that the handler looks them up together when the owner is saved. Each value is still prepared, then allowed, in order. `ModelReferences` implements it; `ReferenceHandler` keeps its three methods. `ReferenceContext::withPath()` gives a context at another path ([#65](https://github.com/folkloreinc/laravel-json-data/issues/65), [docs](docs/json-data.md#handlers)).
- `JsonData::withUnresolvedReferences($model, $attribute)`: the value of a JSON attribute to merge an update into, with the stored references that don't resolve put back ([#57](https://github.com/folkloreinc/laravel-json-data/issues/57), [docs](docs/json-data.md#partial-updates)).
- `JsonData::stored($model, $attribute, withPending: true)`: the stored value with the values assigned and not saved yet, as `JsonData::fill()` merges into it ([#57](https://github.com/folkloreinc/laravel-json-data/issues/57), [docs](docs/json-data.md#stored-references)).
- `Folklore\JsonData\SyncPlan`, the plan of a relation's sync ([#57](https://github.com/folkloreinc/laravel-json-data/issues/57), [docs](docs/json-data.md#planning-a-sync)).
- The `properties` option of the declarations hook is documented; unknown options are ignored ([#57](https://github.com/folkloreinc/laravel-json-data/issues/57), [docs](docs/json-data.md#options)).

### Deprecated

- `JsonDataCast::getPathFromItem()` and `getRelationAndIdFromPath()`, 1.x helpers, removed in 2.0: use `JsonData::reference()` and `JsonData::parse()`. `JsonDataCast::MEDIAS_HANDLE` stays deprecated, removed in 2.0 ([#57](https://github.com/folkloreinc/laravel-json-data/issues/57)).

### Fixed

- A relation declared with `'sync' => true` failed to sync: the cast called `true` as a callable, and a planned sync couldn't compare it (`changed` null). Only a callable `sync` option syncs the relation itself now; `true` syncs it by its kind, as without the option. `SyncPlan::$ids` are the keys the sync gives the relation, unfiltered ([docs](docs/json-data.md#planning-a-sync)).
- The JSON Schema of a reference (`toJsonSchema()`) accepted only its node's key (`^media://.+$`), and refused a reference of another key mapped to the same model (`medias://12`), which the cast, `Json::rules()` and `validatesOnSave()` keep. It accepts every key mapped to the node's model now (`^(?:media|medias)://.+$`). A key with a hyphen is no longer escaped as `\-` there, which a JavaScript validator refuses with the `u` flag. The docs, the roadmap and the status of decision 0023 are brought up to date with the code ([#66](https://github.com/folkloreinc/laravel-json-data/issues/66), [docs](docs/json-data.md#json-schema)).
- The cast walked a JSON value for its paths once per declared pattern outside of reading it: when a value was assigned, when the references of a row were listed or loaded (`JsonData::load()`, `JsonData::references()`) and when its relations were synced. A union's variants multiply the patterns: assigning a document of 120 blocks to a schema of 18 patterns walked it 18 times, and loading 10 such rows 180 times. Each walks the value once now. An assigned value isn't walked into the models it holds, which were read as arrays once per pattern, with their own JSON casts ([#64](https://github.com/folkloreinc/laravel-json-data/issues/64), [docs](docs/json-data.md#when-a-value-is-assigned)).
- The registry of keys and the hooks were static state of the process: a test suite, which boots an application per test, accumulated one more declarer, syncer, unwrapper and discoverer per test, whose first one kept winning with the application it captured, kept the order of the keys mapped by the first test, and refused in every later test a key that a test mapped to another target. They are now held in the container of the application (`JsonDataRegistry`, bound by the service provider): a new application starts without keys or hooks, and a provider that sets them on each boot sets them once per application. `JsonData::flush()` is public, and forgets the models of `discoverUsing()` too; `JsonReferencesRewriteCommand::flushDiscoverers()` is deprecated ([#56](https://github.com/folkloreinc/laravel-json-data/issues/56), [docs](docs/json-data.md#across-applications)).
- References were resolved one by one in validation and when pending values were prepared: the `Reference` rule of `Json::rules()` ran one query per value, so a gallery of 100 media made 100 queries in a form request, and saving a model ran one query per pending identifier. The rule now resolves the identifiers of every value it checks in a validator together, with one `resolveMany()` per key, and the default handler looks up the pending identifiers and references of a key with one `resolveMany()`, then prepares each value with `prepare()`. `allows()` is still checked for each value, and a value that doesn't resolve still fails at its own path. `JsonReference` instantiates a model once per class to read its key name and type, not for each identifier. The docs said that `JsonData::load()` groups references by key: it groups them by model class, attribute, key and handler ([#65](https://github.com/folkloreinc/laravel-json-data/issues/65), [docs](docs/json-data.md#validation-rules), [docs](docs/json-data.md#when-the-model-is-saved), [docs](docs/json-data.md#batch-resolution)).
- `json-data:rewrite-references --from-column` rewrote a reference whose identifier is also a value of the column the key is mapped by, such as `prize://2024` written by a handle made of digits, as if it were of `--from-column`: a second run, or a first run over references the application had already written, changed references it shouldn't. Such references are now left as they are, counted as ambiguous and listed with their row, attribute and path; a second run changes nothing. The table of `--from-column` has an `Ambiguous, left as they are` column ([#72](https://github.com/folkloreinc/laravel-json-data/issues/72), [docs](docs/json-data.md#rewriting-references)).
- `json-data:rewrite-references` changed more of a row than its references: it wrote through the Eloquent builder, which set the row's `updated_at` to the date of the rewrite, and decoded the column into arrays, so every empty object of the column, rewritten or not, was written back as `[]`. It now writes with the query builder, leaving `updated_at` as it is, and keeps empty objects as `{}` ([#71](https://github.com/folkloreinc/laravel-json-data/issues/71), [docs](docs/json-data.md#rewriting-references)).
- The `Union` rule of `Json::rules()` refused a partial update that `JsonData::fill()` accepts: an object without its discriminator, which `fill()` puts into the variant of the stored object. On a stored model, a union that isn't under a list or a map now checks such an object with the rules of the stored object's variant; a new model, or a union under a list or a map, still needs the discriminator ([#62](https://github.com/folkloreinc/laravel-json-data/issues/62), [docs](docs/json-data.md#unions)).
- A reference path of a union's variant applied to the objects of every variant, so a variant's path captured the value of another variant at the same key: a `card` block's translatable `video` reference (`blocks.*.video.*`) read and wrote the `embed` object of a `video` block (`blocks.*.video.embed`) as a reference. A variant's references now apply only to the objects of its type, through a condition on the discriminator beside the path (`when`), on write, on read, when syncing relations and listing references. Two variants may give the same property different options ([#50](https://github.com/folkloreinc/laravel-json-data/issues/50), [docs](docs/json-data.md#unions)).
- A condition whose `at` pattern has `**` inside a segment (`a.x**`) is refused, as one at the segment `**` was: `**` matches any characters, dots included, so it has no fixed position ([#58](https://github.com/folkloreinc/laravel-json-data/issues/58), [docs](docs/json-data.md#conditions)).
- A schema shared by the models that give a key (`CachesJsonDataSchema`) is shared by the requests with the same locales only: the compiled schema holds the columns of translatable nodes for the locales it was built with, and a worker (Octane) keeps the registry from one request to the next. The registry keeps 256 shared schemas at most, dropping the oldest ([#63](https://github.com/folkloreinc/laravel-json-data/issues/63), [docs](docs/json-data.md#schema)).

## [1.0.0-alpha.11] - 2026-12-01

A fix for the reference commands on a model that another discovered model extends (#51).

### Fixed

- `json-data:sync-references` and `json-data:rewrite-references` skip a discovered model that another discovered model extends on the same table and connection, such as a package's model added with `discoverUsing()` that the site extends in `app/Models`: its rows were read twice, once with the parent's declarations, which could plan to detach relations. `-v` says which model is skipped. A model discovered twice is read once, and an abstract model is skipped instead of failing to instantiate, with `--model` too. The models given with `--model` are otherwise read as they are given ([#51](https://github.com/folkloreinc/laravel-json-data/issues/51), [docs](docs/json-data.md#rewriting-references)).

## [1.0.0-alpha.10] - 2026-11-09

References that keep values of their own beside them, such as the edits of an image (#45).

### Added

- `properties()` on a reference node: a reference that keeps values of its own beside it, such as the edits of an image for this use. A value with some of them is stored as `{ "id": "{key}://{identifier}", …properties }`, and reads with its `id` resolved; one without any is stored as the reference string, so stored data keeps its form. Its rules check the `id` and the properties, and its JSON Schema is `oneOf` the string and the object ([#45](https://github.com/folkloreinc/laravel-json-data/issues/45), [docs](docs/json-data.md#references)).

## [1.0.0-alpha.9] - 2026-11-06

A public way to read the declared reference paths, and unwrappers that an application chains before a package's (#42).

### Added

- `JsonData::referencePaths($model, $attribute)`: the reference paths declared for a JSON attribute, from its schema or the declarations hook, as one entry per relation and key (`relation`, `key`, `paths`), without the compiled declarations. It replaces reading the internal `JsonData::declarations()` ([#42](https://github.com/folkloreinc/laravel-json-data/issues/42), [docs](docs/json-data.md#reading-the-declared-paths)).
- `JsonData::unwrapFirstUsing()`: adds an unwrapper asked before the others, the last added first, then the one of `unwrapUsing()`; the first that doesn't return the value unchanged wins. An application handles its own values, such as an entity not saved yet, without replacing a package's callback. `unwrapUsing()` keeps its behaviour: a later call replaces its callback only ([#42](https://github.com/folkloreinc/laravel-json-data/issues/42), [docs](docs/json-data.md#unwrapping-values)).

## [1.0.0-alpha.8] - 2026-11-05

A JSON Schema of the stored value, for documentation, front-end types and tools that write data files ([roadmap](docs/roadmap.md#json-schema-export-100-alpha8)).

### Added

- `toJsonSchema()`: a JSON Schema (draft 2020-12) of a node's stored value, and `Json::toJsonSchema($model, $attribute)` of a whole JSON attribute, with `x-reference`, `x-translatable`, `x-discriminator`, `x-paths` and `x-document` extensions ([#17](https://github.com/folkloreinc/laravel-json-data/issues/17), [docs](docs/json-data.md#json-schema)).

## [1.0.0-alpha.7] - 2026-11-05

A fix for the sites that write a model's JSON raw: its relations are synced however it was written (#37).

### Fixed

- A model whose JSON attribute is written raw (`setRawAttributes()`, without `set()`) and saved with events is synced, even when no model of its class was assigned a JSON value before in the process: the service provider's `saving` listener registers the cast's listeners on the first save of a class that has the cast. Saves without events still aren't synced ([#37](https://github.com/folkloreinc/laravel-json-data/issues/37)).

## [1.0.0-alpha.6] - 2026-11-03

Unions, for the blocks that laravel-folklore 2 stores in the page's JSON ([roadmap](docs/roadmap.md#unions-100-alpha6)).

### Breaking changes

- A schema that declares the same reference path and key twice with different options is refused. Identical declarations, such as a property that variants share, are declared once.

### Added

- `Json::union($discriminator, $variants)`: an object whose schema is chosen by its discriminator, for typed objects such as the blocks of a page. The references of its variants are declared at its path, `JsonData::fill()` puts an object into the variant of its discriminator, and `Json::rules()` checks it with the rules of that variant (the `Union` rule), at their own keys ([docs/json-data.md](docs/json-data.md#unions)).

## [1.0.0-alpha.5] - 2026-11-02

What sites on laravel-folklore 1.1 need to move their JSON data and declarations to 2.0 ([roadmap](docs/roadmap.md#migrating-1x-sites-100-alpha5)).

### Breaking changes

- The `delete` option of a declaration throws `InvalidJsonReference` on a relation that doesn't own its rows (a `BelongsToMany`, a `BelongsTo`), where it deleted the related models themselves, or the parent ([#26](https://github.com/folkloreinc/laravel-json-data/issues/26)).
- `json-data:sync-references` reports a `Deleted` (`To delete`) column.
- `ReferenceType::getKey()` returns `null` for a node named by its relation (`RelationType`, from `Json::relation()`).
- `Json::document()->references()` refuses a reference node without a key.

### Added

- `json-data:rewrite-references --from-column=`: reads the identifiers of `--from` by another column than the one it is mapped by, so that `--from=media --from-column=id --to=media` rewrites `media://12` written by id to `media://med_…` by uid. Identifiers that can't be of that column are left as they are and reported apart ([#23](https://github.com/folkloreinc/laravel-json-data/issues/23)).
- `JsonReference::canIdentify()`: whether a string can be an identifier of a target's column (only digits for an integer key).
- `Json::relation('authors')`: a reference node named by its relation, without a key, which compiles to the declaration of laravel-folklore 1.x (`['relation' => 'authors']`): it writes the first key mapped to the related model, else the relation's name, reads an unmapped key through the owner's relation, and syncs to it. `Json::rules()` checks the key it writes, or, for an unmapped one, the related models. `using()` is refused on it ([#25](https://github.com/folkloreinc/laravel-json-data/issues/25)).
- `paths([...])` on `Json::object()`, `Json::list()`, `Json::map()` and `Json::any()`: reference nodes at paths relative to the node, with `*` segments, compiled as they are written, without describing the structure in between; they add no input key to `JsonData::fill()` and no validation rule ([#27](https://github.com/folkloreinc/laravel-json-data/issues/27)).
- `deletesUnreferenced()` on a reference node with a relation: the `delete` option of a 1.x declaration, which deletes, when the references are synced, the rows of a relation that owns them and that the JSON no longer references ([#26](https://github.com/folkloreinc/laravel-json-data/issues/26)).
- `JsonData::load($models, depth: 3)`: loads the models that the references resolve to in turn, one level at a time, with one query per key for each level, such as the blocks of a page's blocks and their media ([#24](https://github.com/folkloreinc/laravel-json-data/issues/24)).

### Fixed

- The relations of a model's references are synced when another `saved` listener, registered before the cast's, saves the model again (`saveQuietly()`, as eloquent-sluggable does on `saved`): the JSON attributes that changed are recorded when the model is being saved, instead of read with `isDirty()` afterwards ([#22](https://github.com/folkloreinc/laravel-json-data/issues/22)).
- The sync deletes, attaches and plans the rows of a `HasOne` or `HasMany` by the related model's key name, not by an `id` column.
- `json-data:rewrite-references` no longer looks up identifiers that can't be of the column of `--from`, such as a uid where it is an integer key, which PostgreSQL refuses; they are reported as unresolved.

## [1.0.0-alpha.4] - 2026-10-28

Reading JSON columns, faster ([#20](https://github.com/folkloreinc/laravel-json-data/pull/20)).

### Fixed

- Reading a JSON column flattens the stored value once, and each pattern visits those paths, instead of flattening the value again for each pattern. The models that an earlier pattern had put in the value were walked as their arrays by every later pattern, so a `**` pattern could resolve a reference found only in a model's array and set it on that model. Reading the data of a game with 60 questions, 240 references and 25 patterns went from 131 ms to 17 ms.

## [1.0.0-alpha.3] - 2026-10-26

Syncing stored rows ([#5](https://github.com/folkloreinc/laravel-json-data/issues/5)), and the schema of JSON columns, second slice: validation rules ([#15](https://github.com/folkloreinc/laravel-json-data/issues/15), from [#6](https://github.com/folkloreinc/laravel-json-data/issues/6)).

### Breaking changes

- The sync of a relation leaves out the references whose model isn't found through the related model's query, global scopes included, whatever the column of their key. A reference by the related model's key (`medias://999`) was synced without being looked up, which wrote a pivot row to a row that doesn't exist, or failed on a foreign key. A soft-deleted row, or one that a tenant scope hides, is detached on the next sync. The reference stays in the JSON, and `json-data:sync-references` reports it ([#5](https://github.com/folkloreinc/laravel-json-data/issues/5)).

### Added

- `php artisan json-data:sync-references [--model=…] [--chunk=500] [--dry-run]` syncs the relations of the references of stored rows, as a save would, without saving the models and without model events, for rows written by imports, `saveQuietly()` or SQL ([#5](https://github.com/folkloreinc/laravel-json-data/issues/5)). It syncs a row only when its plan changes something, so a second run changes nothing, and reports the rows changed, the keys attached and detached, and the references that don't resolve (listed with `-v`). It finds its models as the rewrite command does, `JsonReferencesRewriteCommand::discoverUsing()` included.
- `JsonDataCast::syncRelations($model, $only, pretend: true)` plans the sync without writing: by relation, the keys it holds (`current`), those to `attach`, `detach` and `delete`, whether it would change (`changed`, `null` when it can't tell) and the references that don't resolve (`unresolved`).
- `JsonData::syncUsing()` takes an optional second callback, which returns the keys the first one has synced for a relation, or `null` when it doesn't sync it. Without it, a plan can't compare the relations such a callback may sync, and the command syncs them on every run.
- `Json::rules(Model $model, ?string $attribute = null)`: the schema of a JSON attribute, or of every attribute that has one, compiled into Laravel validation rules on the keys of the flat input that `JsonData::fill()` reads, for form requests. Types, `min()`, `max()`, `pattern()`, enums, `required()` (which only refuses an empty value on a stored model, and for a node with a default), `nullable()`, nested objects (`array:` under `additional(false)`), lists, maps and the `input()` names.
- The rule objects `Schema\Rules\Reference`, which checks that a reference, a model or an identifier given to a reference node resolves through its handler and is allowed, and `Schema\Rules\Translatable`, which takes a string for the default locale or an object keyed by the locales.
- `illuminate/validation` is required, for `Rule::enum()` and the rule objects.

### Fixed

- A relation declared at several paths takes the options of all its declarations, the first one winning, instead of those of its last declaration only: a `sync` callable or `delete` given at one path was ignored when another path of the relation came after it ([#18](https://github.com/folkloreinc/laravel-json-data/issues/18)).

## [1.0.0-alpha.2] - 2026-10-23

The schema of JSON columns, first slice ([laravel-folklore's decision 0020](https://github.com/folkloreinc/laravel-folklore/pull/106), [#7](https://github.com/folkloreinc/laravel-json-data/issues/7)), and the package's commands under `json-data:`.

### Breaking changes

- The rewrite command is `json-data:rewrite-references`, under the package's name, instead of `folklore:json-references:rewrite` ([#9](https://github.com/folkloreinc/laravel-json-data/issues/9), [decisions/0022](https://github.com/folkloreinc/laravel-json-data/blob/v1.x/docs/decisions/0022-command-names.md)). The old name isn't kept as an alias: scripts, deploy steps and tests that call it move to the new one.

### Added

- `HasJsonDataSchema`: a model declares the schema of a JSON attribute with `jsonDataSchema(string $attribute): ?ObjectType`, on the instance, memoized per instance and attribute. `JsonData::schema()` returns it.
- The fluent factory `Folklore\JsonData\Schema\Json`, macroable, and its nodes: `string()`, `integer()`, `number()`, `boolean()`, `date()`, `datetime()`, `enum()`, `object()` with `additional()`, `list()`, `map()`, `any()`, `reference()` with `relation()` and `using()`, and `document()` with `references()`. Every node has `required()`, `nullable()`, `default()` and `input()`; scalar nodes have `translatable()` and `extract()`.
- A schema compiles into the cast's declarations, its reference paths and extracted columns, before the declarations hook is asked.
- `JsonData::fill(Model $model, array $input)`: a flat input into the JSON attributes that have a schema. Partial updates keep the paths they don't give, `null` clears a path, unresolved references and pending values are kept, `input()` names are read, and a string given to a translatable node goes into the default locale. Defaults are written for the missing paths.
- `InvalidJsonData`: an input key that is neither fillable nor in a schema is refused when its object is `additional(false)`, which is the default under `JsonData::enforceMap()`. So is a locale that isn't configured.
- A reference path with a key and no relation (`Json::reference()` without `relation()`, or `'key'` without `'relation'` in a declaration) is resolved, checked, loaded in batches, listed with a `null` relation and rewritten, but not synced ([#4](https://github.com/folkloreinc/laravel-json-data/issues/4)).
- The locales of translatable nodes come from `LocaleResolver`, bound in the container to `ConfigLocaleResolver`, which reads the new `json-data.locales` and `json-data.default_locale` config, falling back to `app.locale`. The config is published with the `json-data-config` tag.

## [1.0.0-alpha.1] - 2026-10-23

The JSON data of `folklore/laravel-folklore` 2.0.0-alpha.3, in its own package ([laravel-folklore's decision 0021](https://github.com/folkloreinc/laravel-folklore/pull/107), [#1](https://github.com/folkloreinc/laravel-json-data/issues/1)). The changes below are those from laravel-folklore 2.0.0-alpha.3, whose 1.x names stay there.

### Breaking changes

- The namespace is `Folklore\JsonData\`: `JsonDataCast`, `JsonData`, `JsonReference`, `JsonReferenceEntry`, `ReferenceContext`, `ReferenceOperation`, `ModelReferences`, `Exceptions\InvalidJsonReference`, `Exceptions\ReferenceNotAllowed`, `Contracts\ReferenceHandler` and `Console\JsonReferencesRewriteCommand`.
- The cast no longer reads `HasJsonDataRelations` and `HasJsonDataColumnExtract`, which stay in laravel-folklore: a column is declared through `JsonData::declareUsing()` until the schema.
- The cast has no macros (`JsonDataCast::macro()`), which stay in laravel-folklore's cast. A declaration passes callbacks with its `get`, `set` and `before_set` options, or resolves them with its `callbacks` option.
- Entities, the mediatheque's usage graph and the pages models are no longer known: `JsonData::unwrapUsing()`, `JsonData::syncUsing()` and `JsonReferencesRewriteCommand::discoverUsing()` let laravel-folklore plug them in.

### Added

- `JsonData::declareUsing()`: the reference paths and extracted columns of the JSON columns of models without a schema.
- `JsonData::unwrapUsing()`: values that stand for a model, such as entities, turned into the model or its identifier before a handler prepares them.
- `JsonData::syncUsing()`: callbacks that sync a relation instead of the cast.
- `JsonReferencesRewriteCommand::discoverUsing()`: models that the rewrite command looks at by default, besides `app/Models`.
- The `callbacks` option of a declaration, a resolver of its `get`, `set` and `before_set` callbacks by relation.
- `JsonDataServiceProvider`, discovered by Laravel, registers `folklore:json-references:rewrite`.

### Fixed

- The paths of the declarations kept the integer keys of an object at the top level of a column: `{"12": {…}}` matched `*` as `0`, since 1.x merged the paths with `array_merge()`.

### Deprecated

- `JsonDataCast::MEDIAS_HANDLE`, kept for the code that read it in laravel-folklore. Removed in 2.0.

[Unreleased]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.14...v1.x
[1.0.0-alpha.14]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.13...v1.0.0-alpha.14
[1.0.0-alpha.13]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.12...v1.0.0-alpha.13
[1.0.0-alpha.12]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.11...v1.0.0-alpha.12
[1.0.0-alpha.11]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.10...v1.0.0-alpha.11
[1.0.0-alpha.10]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.9...v1.0.0-alpha.10
[1.0.0-alpha.9]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.8...v1.0.0-alpha.9
[1.0.0-alpha.8]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.7...v1.0.0-alpha.8
[1.0.0-alpha.7]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.6...v1.0.0-alpha.7
[1.0.0-alpha.6]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.5...v1.0.0-alpha.6
[1.0.0-alpha.5]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.4...v1.0.0-alpha.5
[1.0.0-alpha.4]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.3...v1.0.0-alpha.4
[1.0.0-alpha.3]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.2...v1.0.0-alpha.3
[1.0.0-alpha.2]: https://github.com/folkloreinc/laravel-json-data/compare/v1.0.0-alpha.1...v1.0.0-alpha.2
[1.0.0-alpha.1]: https://github.com/folkloreinc/laravel-json-data/releases/tag/v1.0.0-alpha.1
