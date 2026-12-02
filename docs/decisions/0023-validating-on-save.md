# 0023: Validating a JSON attribute when its model is saved

- Status: accepted
- Date: 2026-12-01
- Issue: [#16](https://github.com/folkloreinc/laravel-json-data/issues/16)

## Context

`Json::rules()` ([#15](https://github.com/folkloreinc/laravel-json-data/issues/15)) compiles a schema into Laravel rules on the keys of the flat input that `JsonData::fill()` reads, for form requests. It checks one way of writing the data: an import, a seeder, a job, a raw assignment (`$page->data = [...]`) or a repository that merges values bypass it and can store data that the schema refuses.

The roadmap asks for an opt-in check of the stored value whenever the model is saved (`validatesOnSave()`). The issue leaves four questions open: when it runs, what it checks, what it throws, and how a model opts in.

## Decision

**A schema opts in on its root object: `Json::object([...])->validatesOnSave()`.** The opt-in is per JSON attribute, where its schema is declared, and it needs no new interface or trait. `validatesOnSave()` on a node that isn't the root is refused when the schema is compiled.

**It runs in the cast's `saving` listener, before the pending references are prepared** ([0013](0013-defer-prepare-until-saving.md)). It checks the attribute's stored value with the pending values put back at their paths (`storedWithPending()`, what `fill()` merges into). A refused save then has no side effect: no handler has prepared a value yet, so it has not created or uploaded anything. The attributes it checks are those the save writes: every attribute that opts in when the model is created, the dirty ones and those with pending values when it is updated. An attribute that the save doesn't change isn't checked again, so a row stored before the schema changed can still be saved for its other columns.

**It checks the stored value, keyed by its paths, with `Json::rules()`'s compiler in a stored mode.** `RuleBuilder` walks the same nodes and gives the same rules for types, bounds, patterns, enums, lists, maps, unions and translatable values, with these differences:

- Rules are keyed by the attribute and the stored path (`data.blocks.0.body.fr`), not by input keys. `input()` names don't apply.
- `required()` means what it says. The input mode relaxes it on a stored model and for nodes with a default, because `fill()` keeps the stored paths and writes defaults; the stored value has no such help.
- A translatable value must be an object keyed by locales, as it is stored. The input mode also takes a single value for the current locale.
- A reference checks its form, not its target: a reference of the node's key, a model that the key's model accepts, or a value that the handler prepares (an identifier, a file). Resolving each stored reference would query its handler once per reference on every save, and would refuse a save because another value of the attribute refers to a row deleted since. Whether the owner may refer to a new target is still checked by `prepare()`, right after.

**It throws Laravel's `ValidationException`**, with the errors keyed by the attribute and the path. It is what applications already handle: an HTTP request that saves a refused value gets a 422 with its errors, and a form shows them. `InvalidJsonData` stays for schemas that can't compile and for input that `fill()` can't place, which are errors of the code.

## Options not kept

- **When:** on `saving` after the references are prepared. The value would hold only reference strings, but a refused save would come after handlers have prepared values (an upload, a created row) that the save then drops. On `saved`, the row would already be written.
- **Against what:** the flat input of `Json::rules()`. A model saved by code other than `fill()` has no input, and the input keys of a stored value can't always be rebuilt (a nested `input()` name, values merged into the stored ones).
- **A second compiler for stored values.** It would repeat every type and option of `RuleBuilder`, which a stored mode shares.
- **Resolving references.** See above: a query per reference and save, and failures caused by other rows.
- **`InvalidJsonData`**, an `InvalidArgumentException`: it has no error bag, and an HTTP request would get a 500 for a refused value.
- **A method on `HasJsonDataSchema`** (`validatesJsonDataOnSave()`): adding a method to the interface breaks every model that implements it. It also opts in per model rather than per attribute.
- **A trait** with a `saving` listener of its own: its listener would run before or after the cast's depending on which registers first, and a second listener duplicates what the cast already registers for every model class (#37).

## Consequences

- The check runs only when the model is saved with events, as the cast's other listeners do: `saveQuietly()`, `Model::withoutEvents()` and query-builder writes aren't checked. `json-data:sync-references` doesn't check either.
- A save that `fill()` prepared from validated input is checked a second time, against the stored value, without the reference queries.
- The errors of a nested union are added at the paths of its variant (`data.blocks.1.body`), as `Json::rules()` adds them.
