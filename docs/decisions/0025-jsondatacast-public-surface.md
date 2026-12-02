# 0025: The supported surface of `JsonDataCast` at 1.0

- Status: accepted
- Date: 2026-12-02
- Issue: [#57](https://github.com/folkloreinc/laravel-json-data/issues/57)

## Context

`JsonDataCast` holds the cast's `get()` and `set()`, the store of pending values, the registration of listeners, batch loading, the sync and its plan, the reference listing and validation on save. It isn't `final` and has some 40 `protected static` methods, and laravel-folklore extends it (`Folklore\Eloquent\JsonDataCast`, which only adds `Macroable`). Under semver, every public or protected member is API once 1.0 ships. Its public statics take and return arrays without types, and the declarations hook reads an array of options, some of them undocumented.

This proposal lists each member that is reachable from outside today, what it should be at 1.0, why, and who uses it. The consumers were searched on 2026-12-02 in laravel-folklore (`v2.x`) and in the projects of the Folklore workspace (`urbania.ca`, `urbania.media`, `niche`, `contests`, `micromag-kiosk`, `vini-vins.com`, `signelaval.com` and the others), outside `vendor/`. Most sites still use laravel-folklore 1.x's own cast, `Folklore\Eloquent\JsonDataCast` 1.x: their calls are listed because they will reach this class when they upgrade.

Nothing was changed by the proposal. Nicolas decided on 2026-12-02, from the tables below; the decision is recorded in [Decision](#decision), and its implementation is a separate change.

## Proposal

### The class

**Not `final`, with every member outside `CastsAttributes` marked `@internal`**, except those listed as public below. laravel-folklore's subclass is the cast class that sites write in `$casts` (`Folklore\Eloquent\JsonDataCast::class`) until its 3.0, so `final` would break every site that upgrades. Its subclass needs no protected method: it adds `Macroable` and `macroCallbacks()`, which reads its own `static::$macros`, and its macros reach the cast through the `callbacks` option. `@internal` on the protected methods tells subclasses (and Larastan, in their CI) that they aren't supported, without breaking laravel-folklore.

`final` (or a cast that delegates to services) can come in 2.0, when laravel-folklore 3.0 has dropped its subclass.

### Public at 1.0

| Member | Why | Consumers found |
|---|---|---|
| `get()`, `set()` | `CastsAttributes`: Eloquent calls them | Every model that casts with it |
| `syncRelations($model, $only, $pretend)` | The only way to sync a model written without events, or to plan a sync (`--dry-run`); sites call it from repositories. **Its plan should become a typed `SyncPlan` value object** (per relation: `relation`, `ids`, `current`, `attach`, `detach`, `delete`, `changed`, `unresolved`) before 1.0, or the array shape documented as it is | laravel-folklore `Upgrade.php:516,531,731` (reads `changed`, `ids`, `relation.sync` of the plan) and ~20 tests; `urbania.media` `ProjectsRepository.php:214`; `signelaval.com` (commented out) |
| `getValueWithUnresolvedReferences($model, $key)` | What a repository merges a partial update into, without losing the references that don't resolve. Better as `JsonData::withUnresolvedReferences()`, beside `JsonData::stored()`, with this method deprecated | laravel-folklore `Repositories/Entities.php:630,976` |
| `MEDIAS_HANDLE` | Already `@deprecated`, removed in 2.0: kept as it is | `niche` migration `2026_10_25_200001_move_brand_logos_into_images.php:43,77`; laravel-folklore tests |
| `getPathFromItem()`, `getRelationAndIdFromPath()` | 1.x helpers that sites call. Public and `@deprecated`, pointing to `JsonData::reference()` and `JsonData::parse()`, removed in 2.0 | laravel-folklore `tests/Unit/Eloquent/JsonDataCastPathsTest.php`; `urbania.ca` (3) and `micromag-kiosk` (1) `getPathFromItem()`, through laravel-folklore 1.x |

### `@internal` at 1.0

| Member | Why | Consumers found |
|---|---|---|
| `load()`, `references()`, `stored()` | `JsonData::load()`, `JsonData::references()` and `JsonData::stored()` are the documented entries; the cast's are their implementation | `vini-vins.com` `KeepsOtherLocales.php:31` and laravel-folklore `StoredReferencesCheck.php:390` call `JsonDataCast::stored()`: they switch to `JsonData::stored()` |
| `storedWithPending()` | Already `@internal`. A site needs it to merge into what `fill()` merges into: **propose `JsonData::stored($model, $attribute, withPending: true)`** as its public form | `vini-vins.com` `KeepsOtherLocales.php:38` |
| `normalizeJsonDataRelations()` | The normal form of the declarations is the cast's own; consumers read `JsonData::referencePaths()` | laravel-folklore `tests/Unit/Eloquent/JsonDataCastPathsTest.php` only |
| `preparePending()`, `syncSaved()`, `listenWhenSaving()` | Called by the cast's listeners and the service provider | None |
| `castAttributesOf()`, `writeTargetFor()`, `handlerFor()` | Already `@internal`; used by `Filler`, the rules and the commands | None |
| Every `protected static` method (`relations()`, `paths()`, `prepareReference()`, `loadLevel()`, `storedReferences()`, `syncDiff()`, `referencedKeys()`, …) | Implementation; their signatures changed in each alpha (#58, #64, #65 again) | None: laravel-folklore's subclass overrides none |

### The options of the declarations hook

Every option the cast reads from a declaration is documented, and any other is ignored. The cast reads: `relation`, `key`, `using`, `sync`, `delete`, `skip`, `lazy`, `get`, `set`, `before_set`, `callbacks`, `properties` and `when` (#58). **`properties` is missing from the "Options" table of `docs/json-data.md`**: propose documenting it (the names of a reference's properties, written by the schema for `properties()`), since laravel-folklore's converter of 1.x declarations may write it. Refusing unknown options is not proposed: 1.x declarations carry options of their own that the adapter passes through.

### Added in this round, public

`PathPattern` (#58), `Contracts\CachesJsonDataSchema` (#63) and `Contracts\LooksUpReferencesTogether` with `ReferenceContext::withPath()` (#65) are public API; `JsonDataRegistry` (#56) and `Support\Paths` are `@internal`.

## Decision

Guiding rule: **the public API is as small as possible.** This is still an alpha, so a member with one known caller moves now, without a deprecation; only the members that sites reach when they leave laravel-folklore 1.x go through one.

1. **The class stays non-`final` at 1.0.** Every member outside `get()`, `set()` and the public members below is `@internal`, the `protected static` methods included. `final` and the split of the class come in 2.0.
2. **`syncRelations($model, $only, $pretend)` stays public** and returns, by relation name, a `Folklore\JsonData\SyncPlan`: a `final`, readonly value object instead of an array. It has what the known consumers read, and what `json-data:sync-references --dry-run` prints:

   | Property | Type | Read by |
   |---|---|---|
   | `relation` | `string`, the relation's name, also the key of the plan | The command (`-v` lines) |
   | `ids` | `list<int\|string>`, the keys of the referenced models | laravel-folklore `Upgrade.php` and its tests |
   | `sync` | `bool`, the relation's `sync` option | laravel-folklore `Upgrade.php` (`relation.sync`) |
   | `changed` | `bool\|null`: null when a callback syncs the relation without saying what it synced, or without `pretend` | laravel-folklore `Upgrade.php`, the command |
   | `attach`, `detach`, `delete` | `list<int\|string>`, empty without `pretend` | The command (counts and `-v` lines) |
   | `unresolved` | `list<JsonReferenceEntry>`, empty without `pretend` | The command (`-v` lines) |

   Dropped from the array: **`relation` as the array of the declaration's options**, of which consumers read only `sync`, which becomes its own property: the options are the cast's normal form, `@internal` (item 1); and **`current`**, the keys the relation holds before the sync, which nothing reads: it is the input of `attach`, `detach` and `delete`, which say what changes.
3. **`getValueWithUnresolvedReferences()` becomes `JsonData::withUnresolvedReferences($model, $attribute)`.** The cast's method is `@internal` at once, without a deprecation: laravel-folklore `v2.x` is its only caller, and follows in [folkloreinc/laravel-folklore#246](https://github.com/folkloreinc/laravel-folklore/issues/246).
4. **`JsonData::stored($model, $attribute, withPending: true)`** is the public form of `storedWithPending()`. `stored()`, `storedWithPending()`, `load()` and `references()` on the cast are `@internal`; `JsonData::stored()`, `JsonData::load()` and `JsonData::references()` are the public entries.
5. **`MEDIAS_HANDLE`, `getPathFromItem()` and `getRelationAndIdFromPath()` stay public and `@deprecated`**, removed in 2.0, as proposed: sites reach them when they leave laravel-folklore 1.x. The helpers point to `JsonData::reference()` and `JsonData::parse()`.
6. **The options of the declarations hook:** `properties` is documented in the options table. Unknown options are ignored, not refused.
7. **Added this round, as proposed:** `PathPattern`, `Contracts\CachesJsonDataSchema`, `Contracts\LooksUpReferencesTogether` and `ReferenceContext::withPath()` are public; `JsonDataRegistry` and `Support\Paths` are `@internal`.

## Options not kept

- **`final` at 1.0**: breaks laravel-folklore's `Folklore\Eloquent\JsonDataCast`, the class sites write in `$casts`, until its 3.0.
- **Splitting the class (resolver, writer with the pending store, syncer) before 1.0**: the right shape for 2.0, but a large change that the alphas don't need, once the protected methods are `@internal`. It can be done under `@internal` at any time.
- **Keeping the protected methods supported**: freezes signatures that #58, #64 and #65 each changed again.

## Consequences

In this package, one change, with its changelog entries under **Breaking changes** where they break:

- `@internal` on every member of `JsonDataCast` outside `get()`, `set()`, `syncRelations()` and the deprecated 1.x members; `getValueWithUnresolvedReferences()` is `@internal` without a deprecation.
- `JsonData::withUnresolvedReferences()` and the `withPending` argument of `JsonData::stored()` are added.
- `SyncPlan` is added, and `syncRelations()` returns it instead of an array. The sync command reads it.
- `properties` is documented in the options table of the declarations hook.

What laravel-folklore has to change, for [folkloreinc/laravel-folklore#246](https://github.com/folkloreinc/laravel-folklore/issues/246), when it requires the alpha that ships this:

- `Repositories/Entities.php:630,976`: `JsonDataCast::getValueWithUnresolvedReferences($model, $attribute)` becomes `JsonData::withUnresolvedReferences($model, $attribute)`; drop the two entries of `phpstan-baseline.neon` that name the old method.
- `Upgrade/Upgrade.php:563-564`: the plan is a `SyncPlan`: `$plan['changed'] ?? false` becomes `$plan->changed`.
- `Upgrade/Upgrade.php:826-833`: `$plan['relation']['sync'] ?? true` becomes `$plan->sync`, and `$plan['ids']` becomes `$plan->ids`.
- `tests/Feature/Eloquent/JsonDataCastTest.php:204-206`, and any other test that reads a plan: `$map['medias']['ids']` becomes `$map['medias']->ids`.
- `tests/Unit/Eloquent/JsonDataCastPathsTest.php`: `JsonDataCast::normalizeJsonDataRelations()` is `@internal`; the test asserts the normal form through `JsonData::referencePaths()` instead.
- Nothing for its subclass `Folklore\Eloquent\JsonDataCast`, which overrides no protected method, and nothing for its calls of `JsonData::stored()`, which are already the public form.

A site that calls `JsonDataCast::stored()` or `storedWithPending()` switches to `JsonData::stored()`, with `withPending: true` for the second.
