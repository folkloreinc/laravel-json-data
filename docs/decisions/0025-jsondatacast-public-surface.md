# 0025: The supported surface of `JsonDataCast` at 1.0

- Status: proposed
- Date: 2026-12-02
- Issue: [#57](https://github.com/folkloreinc/laravel-json-data/issues/57)

## Context

`JsonDataCast` holds the cast's `get()` and `set()`, the store of pending values, the registration of listeners, batch loading, the sync and its plan, the reference listing and validation on save. It isn't `final` and has some 40 `protected static` methods, and laravel-folklore extends it (`Folklore\Eloquent\JsonDataCast`, which only adds `Macroable`). Under semver, every public or protected member is API once 1.0 ships. Its public statics take and return arrays without types, and the declarations hook reads an array of options, some of them undocumented.

This proposal lists each member that is reachable from outside today, what it should be at 1.0, why, and who uses it. The consumers were searched on 2026-12-02 in laravel-folklore (`v2.x`) and in the projects of the Folklore workspace (`urbania.ca`, `urbania.media`, `niche`, `contests`, `micromag-kiosk`, `vini-vins.com`, `signelaval.com` and the others), outside `vendor/`. Most sites still use laravel-folklore 1.x's own cast, `Folklore\Eloquent\JsonDataCast` 1.x: their calls are listed because they will reach this class when they upgrade.

Nothing is changed by this proposal. Nicolas decides from the tables below; the decision then becomes the change.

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

## Options not kept

- **`final` at 1.0**: breaks laravel-folklore's `Folklore\Eloquent\JsonDataCast`, the class sites write in `$casts`, until its 3.0.
- **Splitting the class (resolver, writer with the pending store, syncer) before 1.0**: the right shape for 2.0, but a large change that the alphas don't need, once the protected methods are `@internal`. It can be done under `@internal` at any time.
- **Keeping the protected methods supported**: freezes signatures that #58, #64 and #65 each changed again.

## Consequences, if accepted

- `@internal` on the members above, and `JsonData::withUnresolvedReferences()` and `JsonData::stored(..., withPending: true)` added, with the cast's methods deprecated.
- A `SyncPlan` value object for `syncRelations(..., pretend: true)`: breaking for laravel-folklore's `Upgrade.php`, which reads the plan as an array (a linked PR there).
- `properties` documented in the options table.
- laravel-folklore and `vini-vins.com` replace `JsonDataCast::stored()` with `JsonData::stored()`.
