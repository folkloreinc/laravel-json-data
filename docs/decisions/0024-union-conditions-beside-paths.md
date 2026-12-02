# 0024: A union's conditions are data beside its reference paths

- Status: accepted
- Date: 2026-12-02
- Issue: [#58](https://github.com/folkloreinc/laravel-json-data/issues/58)

## Context

A reference path of a union's variant must apply only to the objects of that variant: `card`'s translatable `video` (`blocks.*.video.*`) must not read the `embed` object of a `video` block (`blocks.*.video.embed`) as a reference ([#50](https://github.com/folkloreinc/laravel-json-data/issues/50)). The fix of #50, not released, wrote the condition inside the path string: `blocks.*[type=card].video.*`, parsed by the `@internal` `Support\Paths`.

That string left the package, through the compiled declarations, `JsonData::referencePaths()` and the declarations hook, and it raised problems of its own:

- Consumers that match the paths need the parser, and there was no public one. laravel-folklore's `folklore:upgrade --check` read `[type=image]` literally and reported every block reference as undeclared; its fix calls the `@internal` `Paths::matching()`.
- The grammar wasn't closed: a property named `size[w=h]` read as a condition, since names refused only `.` and `*`.
- A condition after `**`, which has no fixed position, was silently ignored.
- Merging the variants that declare a property the same way was string surgery: `Compiler::mergeConditions()` exploded the paths on dots and rebuilt `[type=image|gallery]` with a regular expression.

Nicolas decided on 2026-12-02 to carry the conditions beside the path, as data.

## Decision

**Reference paths stay plain.** A union's variant declares its references at the union's path (`blocks.*.media`), as alpha.11 did, and the condition on its discriminator is a declaration option, `when`:

```php
['path' => 'blocks.*.media', 'key' => 'medias', 'relation' => 'medias', 'when' => [
    ['at' => 'blocks.*', 'key' => 'type', 'in' => ['image', 'gallery']],
]]
```

`at` is a pattern of the first segments of the path, `key` a key of the value there, and `in` the values it may have. A nested union adds its own condition, outermost first. The declarations hook takes the same option, so a site without a schema can declare a condition too.

**The path grammar has three tokens:** `.` between segments, `*` for one segment and `**` for any number. Every other character matches itself, so `[`, `]`, `=` and `|` in a property name need no escaping and aren't refused. Names keep refusing `.` and `*`, which a path can't address ([#59](https://github.com/folkloreinc/laravel-json-data/issues/59)). The keys and values of a condition are data: they need no encoding either.

**A condition that can't apply is refused** with `InvalidJsonData` when the declarations are read: an `at` that isn't the first segments of the path, an `at` under `**`, an empty key, no values, or a value that isn't a string or an integer.

**`Folklore\JsonData\PathPattern` is the public matcher**: a final, immutable value object of a path and its conditions, which validates them when it is built. `matches($path, $data)` tells whether a path of the data matches, and `PathPattern::matching($patterns, $data)` gives the paths of the data that any pattern matches, in the order of the data. `PathPattern::from()` takes a path, an array or a pattern; `toArray()` gives the array back. The cast and `Support\Paths`, still `@internal`, use it.

**`JsonData::referencePaths()` keeps `paths`, and adds `patterns`.** `paths` are the plain patterns, each once, as in alpha.11: they match the objects of every variant. `patterns` gives each path with its conditions, as arrays that `PathPattern::from()` reads.

**Variants that declare a property the same way merge their `in` lists**: two declarations with the same path and options whose conditions differ only in the values of one condition, at the same `at` and key, become one.

## Options not kept

- **Conditions inside the path string** (#50, not released). See the context: a parser every consumer needs, names to refuse or escape, and string surgery to merge variants.
- **`JsonData::matching($patterns, $data)`** instead of a value object. `JsonData` is the facade of the registry and its hooks, whose static surface #57 already finds too large. A value object validates a pattern once when it is built, keeps its compiled expression, and can be reused across the rows of a batch; a static function would take arrays without types and validate them on each call. A consumer that holds arrays still calls `PathPattern::matching()` with them.
- **Conditions keyed by path in `referencePaths()`** (`'when' => ['blocks.*.media' => […]]`). Variants that declare the same path with different options, such as a relation in one and none in another, give the same path twice with different conditions: a map by path can't hold both.
- **Patterns as `PathPattern` objects in `referencePaths()`.** Arrays keep the entry data that can be compared, logged or serialized, as the rest of the entry; `PathPattern::from()` turns them into objects.

## Consequences

- The compiled declarations and `referencePaths()` give the same `paths` as alpha.11. Code that matched them as plain patterns matches every variant, as before #50; to match one variant, it reads `patterns`.
- laravel-folklore's `StoredReferencesCheck` replaces `Support\Paths::matching()`, which is `@internal`, with `PathPattern::matching()` over the `patterns` of each entry.
- `Support\Paths` loses `condition()` and `withoutConditions()`, which no released version had.
- A declarations hook that wrote `[type=card]` in a path, as the unreleased #50 did, now declares a path with those characters as a key. No release produced that form.
