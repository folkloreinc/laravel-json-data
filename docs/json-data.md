# JSON data and references (`JsonDataCast`)

Specification of `JsonDataCast`. It was built in `folklore/laravel-folklore` 2, designed in [folkloreinc/laravel-folklore#56](https://github.com/folkloreinc/laravel-folklore/issues/56#issuecomment-6344885526) and recorded in [decisions](decisions/) 0005 to 0007, 0013 and 0016, then moved to this package ([laravel-folklore's decision 0021](https://github.com/folkloreinc/laravel-folklore/blob/v2.x/docs/decisions/0021-json-data-package.md)). The 1.x behaviour it starts from is described in laravel-folklore's [current-state.md](https://github.com/folkloreinc/laravel-folklore/blob/v2.x/docs/current-state.md#jsondatacast).

A model declares its JSON columns with `jsonDataSchema()` ([Schema](#schema), [laravel-folklore's decision 0020](https://github.com/folkloreinc/laravel-folklore/blob/v2.x/docs/decisions/0020-json-schema.md)). For the models without a schema, the cast takes its declarations from a hook ([Hooks](#hooks)): laravel-folklore feeds its 1.x declarations through it. Numbers like #59 below are issues and pull requests of `folkloreinc/laravel-folklore`.

## Goals

- Data stored by laravel-folklore 1.x keeps working: `relation://id` references, and, through laravel-folklore's adapter, `getJsonDataRelations()`, the column extraction, and entities that read resolved models in `data` (`to_entity(data_get($this->data, 'image.fr'))`).
- A reference can be read without the model that holds it: by a recursive path, by the reference listing, by a JavaScript reader. Renaming a relation no longer breaks stored data.
- The references of a whole collection of models resolve in one query per key and JSON attribute, and a decoded value is not decoded and resolved again on every access.
- What a reference points to decides how a value is prepared and resolved. The kind of Eloquent relation decides how it is synced.
- Upgraded sites declare nothing new. New projects can be strict.

## Vocabulary

| Term | Meaning |
|---|---|
| Column | A model attribute cast with `JsonDataCast` (`data`, `images`, `body`) |
| Path | Where references are in the column's value: `logo`, `image.*`, `prizes.*.prize`, `body.**` |
| Relation | The Eloquent relation a path is declared with (`medias`, `parent`), used to sync |
| Reference | The stored string: `{key}://{identifier}` (`media://med_01J…`, `medias://12`, `prize://grand-prize`) |
| Key | The part before `://`. In 1.x, the name of the relation method; in 2.0, an entry of the registry |
| Handler | The class that prepares, resolves and checks the values of one key (a `ReferenceHandler`) |

## Stored format

A reference is a string `{key}://{identifier}`:

- `key` matches `[A-Za-z][A-Za-z0-9_-]*` (`JsonData::KEY_PATTERN`). Mapped keys are lowercase by convention; unmapped 1.x keys are relation names, which may be in camel case;
- `identifier` is the value of the key's identifier column, as a string. It is never empty and has no whitespace.

The format is unchanged from 1.x, so JavaScript code that reads `relation://id` today keeps working. A reference node with [`properties()`](#references) stores an object around the reference when the value has one of them: `{"id": "media://med_…", "transform": {…}}`. Since a key now always means the same model, a reader outside PHP can tell what a reference points to from its key alone.

## The registry of keys

A **global registry** maps each key to a model and its identifier column, like Eloquent's morph map. It is set once, in a service provider:

```php
use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonReference;

JsonData::map([
    'media' => JsonReference::to(Media::class)->by('uid')->using(MediaReferences::class),
    'medias' => JsonReference::to(Media::class)->by('id')->using(MediaReferences::class),
    'prize' => JsonReference::to(Prize::class)->by('handle'),
    'blocks' => Block::class, // by its key name, with the default handler
]);
```

- A key maps to a class name (by the model's key name, default handler), to `[Model::class, 'column']` (default handler), or to a `JsonReference` (column and handler).
- `map()` can be called more than once; a later call adds keys. Mapping a key twice to different targets throws.
- Modules register their own keys: the medias module registers `media` and `medias` ([below](#media-references)).
- `JsonData::enforceMap([...])` maps the given keys and rejects every key that isn't mapped, on read and on write. New projects use it.
- Without `enforceMap()`, a key that isn't mapped falls back to **the relation of the same name on the model that holds it**, as in 1.x: `blocks://3` in a model with a `blocks()` relation is a block, by the related model's key. That is how upgraded sites keep working without declaring anything.

The registry is read by the cast, the reference listing and the rewrite command. Nothing else keeps a list of keys.

## Schema

A model declares its JSON columns with a schema per attribute (`HasJsonDataSchema`), built with the fluent factory `Json` ([laravel-folklore's decision 0020](https://github.com/folkloreinc/laravel-folklore/blob/v2.x/docs/decisions/0020-json-schema.md), [#6](https://github.com/folkloreinc/laravel-json-data/issues/6)). This is the package's only way to declare a column; the declarations hook is there for laravel-folklore's 1.x declarations.

```php
use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;

class Offer extends Model implements HasJsonDataSchema
{
    protected $casts = ['data' => JsonDataCast::class];

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        return match ($attribute) {
            'data' => Json::object([
                'name' => Json::string()->translatable()->required()->max(120)->extract('name_{locale}'),
                'benefits' => Json::list(Json::string()->max(200))->max(10),
                'seo' => Json::object([
                    'title' => Json::string()->input('seo_title'),
                ]),
                'prize' => Json::reference('prize')->relation('prizes'),
                'source' => Json::reference('revision'),
                'body' => Json::document()->references('media'),
                'status' => Json::enum(OfferStatus::class)->default(OfferStatus::Draft),
            ])->additional(false),
            default => null,
        };
    }
}
```

- The method runs on the instance, so a schema can depend on the model's attributes: the fields of its type, for example. It is memoized per instance and attribute, so a schema that depends on an attribute is built from its value when the schema is first needed. A schema that reads its own JSON attribute while it is built reads it without a schema.
- A schema is built and compiled once per model. A batch of rows (`JsonData::load()`, the commands) builds it once per row, a whole tree of union variants each time. A model that implements `CachesJsonDataSchema` gives a key for each attribute's schema, `jsonDataSchemaKey(string $attribute): ?string`: what the schema depends on, such as the attribute that chooses its type, or a constant when it depends on nothing. The models of its class that give the same key share one schema, built and compiled once per application; `null` builds the model's own ([#63](https://github.com/folkloreinc/laravel-json-data/issues/63)).

  ```php
  class Page extends Model implements CachesJsonDataSchema
  {
      public function jsonDataSchemaKey(string $attribute): ?string
      {
          // The fields of a page depend on its type only
          $type = $this->getAttributes()['type'] ?? null;

          return is_string($type) ? $type : null;
      }
  }
  ```

  A key that leaves out something the schema depends on gives a model the schema of another: when in doubt, return `null`.

  The shared schemas are kept by the application's registry, which a worker (Octane) keeps from one request to the next. The locales of translatable nodes ([Locales](#locales)) are part of the key, so a request with other locales builds its own; anything else the schema reads from the request, such as the user or the tenant, belongs in the key. The registry keeps 256 shared schemas at most and drops the oldest past that, so a key with many values rebuilds schemas instead of growing the worker's memory: a key should have a few values, such as a type.
- For an attribute whose schema is `null`, or a model without `HasJsonDataSchema`, the cast asks the declarations hook ([Hooks](#hooks)).
- `JsonData::schema($model, 'data')` returns the schema of an attribute.

### Nodes

| Node | Stored as | Options |
|---|---|---|
| `Json::string()` | A string | `min()`, `max()` (length), `pattern()` |
| `Json::integer()`, `Json::number()` | A number | `min()`, `max()` |
| `Json::boolean()` | A boolean | |
| `Json::date()`, `Json::datetime()` | An ISO 8601 string: `2026-10-23`, `2026-10-23T14:30:00+00:00` | A `DateTimeInterface` given is formatted |
| `Json::enum(BackedEnum::class)`, `Json::enum([...])` | The enum's value | A case given is stored as its value |
| `Json::object([...])` | An object | `additional(bool)`: whether keys outside the schema are kept; `paths()` |
| `Json::list(node)` | An array | `min()`, `max()` (length); `paths()` |
| `Json::map(node)` | An object with any keys | `min()`, `max()` (number of keys); `paths()` |
| `Json::any()` | Any value, not looked into | For data the application doesn't describe yet; `paths()` |
| `Json::union(discriminator, [value => object])` | The object of the variant its discriminator names, with the discriminator first | See [Unions](#unions) |
| `Json::reference(key)` | `{key}://{identifier}`, or `{"id": "{key}://{identifier}", …}` with `properties()` | `relation()`, `using()`, `deletesUnreferenced()`, `properties()` |
| `Json::relation(relation)` | `{key}://{identifier}`, with the key of the relation's related model | A reference without a key, as a 1.x declaration; `deletesUnreferenced()` |
| `Json::document()` | A document (ProseMirror JSON…), as given | `references(...)` |

Every node has `required()`, `nullable()`, `default()` and `input()`. A scalar node (a string, a number, a boolean, a date, an enum or a reference) also has `translatable()` and `extract()`.

- `required()`, `nullable()`, `min()`, `max()` and `pattern()` are checked by the [validation rules](#validation-rules), not when the value is filled or saved.
- `translatable()` stores the value as an object keyed by locale (`{"fr": "…", "en": "…"}`), from the [locales](#locales).
- `input('seo_title')` reads the node from that key of the flat input ([Filling](#filling)), instead of its name. Not under a list, a map or a union.
- `extract('name_sort')` copies the value into a column of the model when it is written, to sort or search on it, as the `columns` of a declaration. A translatable node is copied into one column per locale, named with a `{locale}` placeholder (`name_{locale}`). Not under a list, a map or a union.
- `default()` is written by `JsonData::fill()` when neither the input nor the stored value has the path ([Filling](#filling)).
- `Json` is macroable: laravel-folklore's medias module adds `Json::media()`, a `Json::reference()` with the key it writes, synced to `medias`. This package doesn't know media.
- Property names are not empty and have no `.` or `*`, which a [path](#paths) can't address. Any other character, such as `[`, `]`, `=` or `|`, is a plain character of the path.

### Unions

`Json::union('type', [...])` is an object whose schema is chosen by one of its properties, the discriminator: each of its values has its own object, a variant. The typed blocks of a page are a list of unions:

```php
function blocks(int $depth = 3): UnionType
{
    $variants = [
        'text' => Json::object(['body' => Json::string()->translatable()->required()])->additional(false),
        'image' => Json::object(['media' => Json::reference('media')->relation('medias'), 'caption' => Json::string()])->additional(false),
    ];
    if ($depth > 1) {
        $variants['stack'] = Json::object(['blocks' => Json::list(blocks($depth - 1))])->additional(false);
    }

    return Json::union('type', $variants);
}

Json::object(['blocks' => Json::list(blocks())])->additional(false);
// stored: {"blocks": [{"type": "text", "body": {"fr": "…"}}, {"type": "stack", "blocks": [{"type": "image", "media": "media://med_…"}]}]}
```

- **The discriminator** is written by the union, first in the stored object: a variant doesn't declare it. Its values are the keys of the variants.
- **References.** The references of a variant are declared at the union's path (`blocks.*.media`, `blocks.*.blocks.*.media`), with a [condition](#conditions) on the discriminator beside the path, in its `when` option: `['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]`, and one per union for nested unions. They apply only to the stored objects of that type, so two variants can give the same key different shapes, such as a reference in one and an object in another. An object without a discriminator, or with one that isn't a variant, has no references. Variants that declare a property the same way declare it once, with their values in the condition (`'in' => ['image', 'gallery']`); variants that give it different options declare it once each ([decisions/0024](decisions/0024-union-conditions-beside-paths.md)).
- **Nesting** is built down to a depth: a node holds its children from its construction, so a schema can't contain itself. Each level adds its paths.
- **`JsonData::fill()`** puts an object given for a union into the variant of its discriminator, or else of the stored object's. An object of the stored type replaces the properties it gives and keeps the others, as an object does; another type starts from nothing, since the stored properties are another variant's. A discriminator that isn't one of the variants is refused with `InvalidJsonData`, and so is a key outside a variant that is `additional(false)`. Defaults are written for the variant.
- **`Json::rules()`** gives a union the `Union` rule: its discriminator is one of the variants, and its object is checked with the rules of that variant, whose errors are added at their own keys (`blocks.0.body`, `blocks.2.blocks.0.media`). `validated()` keeps the whole object. As `fill()` does, an object without the discriminator, on a stored model, is checked with the variant of the stored object, unless the union is under a list or a map; a new model needs it ([#62](https://github.com/folkloreinc/laravel-json-data/issues/62)).
- A node under a union has no `input()` name and no `extract()`, as under a list.

### References

A schema compiles into the declarations of the [hook](#declaring-paths), so a column declared either way behaves the same:

| Node | Declaration |
|---|---|
| `'prize' => Json::reference('prize')->relation('prizes')` | `['path' => 'prize', 'key' => 'prize', 'relation' => 'prizes']` |
| `'image' => Json::media()->translatable()` | `['path' => 'image.*', 'key' => 'media', 'relation' => 'medias']` |
| `'prizes' => Json::list(Json::object(['prize' => Json::reference('prize')]))` | `['path' => 'prizes.*.prize', 'key' => 'prize']` |
| `'credits' => Json::list(Json::object(['author' => Json::relation('authors')]))` | `['path' => 'credits.*.author', 'relation' => 'authors']` |
| `'body' => Json::document()->references('media', Json::reference('prize')->relation('prizes'))` | `['path' => 'body.**', 'key' => 'media']` and `['path' => 'body.**', 'key' => 'prize', 'relation' => 'prizes']` |

- The key must be mapped ([The registry of keys](#the-registry-of-keys)): it is the key written, and its handler applies, or the node's `using()` handler.
- With `relation()`, the references are synced to that relation of the model ([Syncing](#syncing)), whose related model must be the key's model.
- **Without a relation, a reference is resolved, checked with `allows()`, loaded in batches and listed (with a `null` relation), but not synced** ([#4](https://github.com/folkloreinc/laravel-json-data/issues/4)). Every mapped key of the key's model is accepted at its path, and the rewrite command rewrites it. A record of where a row came from, or of the record a snapshot was taken from, needs no relation.
- `document()->references()` takes keys, or reference nodes to give them a relation. Its references are found at any depth, as `**` ([Paths](#paths)). A node without a key isn't one of them: at any depth, only mapped keys are references.
- **`Json::relation('authors')` is a reference named by its relation, without a key**, as a declaration of laravel-folklore 1.x (`'credits.*.author' => 'authors'`), so that a 1.x model moves to a schema without mapping the keys of its relations ([#25](https://github.com/folkloreinc/laravel-json-data/issues/25)). It does what the cast does for that declaration:
  - **write:** the first key mapped to the relation's related model, else the relation's name (`authors://12`). Under `enforceMap()`, an unmapped related model throws;
  - **read:** a mapped key by its handler, in batches; a key that isn't mapped through the owner's relation, so only the rows attached to the owner ([decisions/0016](decisions/0016-scope-of-unmapped-keys.md)). When the site maps the key later, the same node reads by its column, attached or not: that choice stays the site's;
  - **sync:** to the relation, as `Json::reference()->relation()`;
  - **validation:** the [rule](#validation-rules) checks the key that the node writes for the related model; for an unmapped one, it accepts a model of the related class, one of its ids, or a reference of the relation's name;
  - `translatable()` and `extract()` as on any reference node. `using()` is refused: the handler is the written key's, so map the key and use `Json::reference()->using()`.
- **`paths([...])`**, on an object, a list, a map or `Json::any()`, declares reference nodes at paths relative to the node, without describing the structure in between, as a 1.x declaration names only the paths of its references ([#27](https://github.com/folkloreinc/laravel-json-data/issues/27)):

  ```php
  'blocks' => Json::any()->paths([
      '*.media' => Json::media(),
      '*.blocks.*.media' => Json::media(),
      '*.blocks.*.blocks.*.media' => Json::media(),
  ]),
  // blocks.*.media, blocks.*.blocks.*.media, blocks.*.blocks.*.blocks.*.media

  'cards' => Json::map(Json::media())->paths(['fr.*' => Json::media()]),
  // cards.* and cards.fr.*
  ```

  - The nodes are reference nodes (`Json::reference()`, `Json::relation()`, laravel-folklore's `Json::media()`), with their options; a translatable one adds `.*`. `extract()` and `input()` are refused, as under a list or a map.
  - A path doesn't describe the structure: it adds no input key to `JsonData::fill()` and no validation rule. The node it is chained on fills and validates as it does without it (`Json::any()`: as given, with no rules).
  - Segments are property names or `*`, with no `**` (`Json::document()->references()` covers any depth). On an object, a path that starts with one of its properties is refused: declare it on that property.
  - Use it when a full schema would describe levels the application doesn't otherwise need, such as blocks of blocks, or paths that aren't one tree (`cards.*` and `cards.fr.*`). A schema that describes the structure gets its validation rules and filling too.
- **`properties([...])`** lets a reference keep values of its own beside it, such as the edits of an image for this use (laravel-folklore's block images keep their crop this way):

  ```php
  'image' => Json::reference('media')->relation('medias')->properties([
      'transform' => Json::object()->additional()->nullable(),
  ]),
  // given ['id' => 'med_…', 'transform' => ['crop' => [...]]]: stored {"id": "media://med_…", "transform": {"crop": {...}}}
  // given ['id' => 'med_…'], 'med_…' or a model:            stored "media://med_…"
  ```

  - **Write:** an object with an `id`, the reference in any form its handler takes, and some of the properties is stored as `{ "id": "{key}://{identifier}", …properties }`, in the declared order. Its other keys are left out, and so are the properties that are `null` or empty. An object without any of them, or a value of another form (a model, an identifier, a reference), is stored as the reference string, as without properties: data stored before keeps its form until a value gives a property.
  - **Read:** the object's `id` is resolved like any reference (`$data['image']['id']` is the model), and the properties are returned as stored. A reference string reads as its model, as before.
  - The reference is declared at the node's path and at its `id` (`['path' => ['image', 'image.id'], …, 'properties' => ['transform']]`), so it is synced, listed (at `image.id`), loaded in batches and rewritten wherever it is. A translatable node has an object per locale (`cover.*`, `cover.*.id`).
  - **Validation:** the [rule](#validation-rules) checks the object's `id` as a reference, and each property has its own rules (`image.transform`). **JSON Schema:** `oneOf` the reference string and the object.
  - Properties are optional plain values: a property named `id`, `required()`, with an `input()` name, an `extract()` column, or a reference under it is refused with `InvalidJsonData`.
- **`deletesUnreferenced()`** on a node with a relation deletes, when the references are synced, the rows of the relation that the JSON no longer references: the `delete` option of a 1.x declaration, which it compiles to (`'uris' => Json::list(Json::relation('uris')->deletesUnreferenced())`) ([#26](https://github.com/folkloreinc/laravel-json-data/issues/26)). See [Syncing](#syncing).

### Filling

`JsonData::fill(Model $model, array $input): void` puts a flat input into the JSON attributes of a model that have a schema. Clients send `name`, never `data.name`:

```php
$offer = new Offer;
$offer->fill($input);            // the model's fillable attributes
JsonData::fill($offer, $input);  // its JSON attributes
$offer->save();
```

- **The input keys** are the root properties of each schema, by their name, and the nodes with an `input()` name, at any depth outside lists and maps. A root property with an `input()` name is read from that name only. A nested object is given as an object under its root property (`'seo' => ['title' => '…']`), or by the `input()` names of its nodes.
- **A partial update** replaces the paths it gives and keeps the others. An object given for an object node replaces the properties it gives and keeps the others; a list, a map, a document or `any` replaces the stored value.
- **`null` clears a path**: it is stored as `null`.
- **The input is merged into the stored value**, with its references as `{key}://{identifier}` strings, so the references that don't resolve are kept as they are, as the repositories do since 1.1.8. The values assigned since the model was saved and not prepared yet are kept too.
- **A translatable node**: a string goes into the default locale, and an object keyed by locale replaces the locales it gives and keeps the others. A locale that isn't one of the locales is refused with `InvalidJsonData`.
- **Defaults** are written for the paths that neither the input nor the stored value has: in each object of the value, including those of its lists and maps. They are written into the attributes that the input fills, and into every attribute of a model that doesn't exist yet. A path stored as `null` keeps its `null`.
- **Values** are stored as their nodes store them: an enum case as its value, a date as its ISO 8601 string. Anything else is put as it is given: references are prepared by their handler when the model is saved ([Writing](#writing)), and the other values are checked by the [validation rules](#validation-rules), before filling.
- **The model's own attributes stay Eloquent's**: `fill()` doesn't set them.

**Unknown keys.** A key of the input that is neither fillable on the model (`isFillable()`) nor an input key of one of its schemas is refused with `InvalidJsonData`, which lists them, when the root of one of the model's schemas is `additional(false)`. Otherwise it is ignored, as `fill()` ignores an attribute that isn't fillable. A key of an object given for an object node that the node doesn't have is refused when that object is `additional(false)`, and kept otherwise. Nothing is filled when a key is refused.

An object allows additional keys by default, and refuses them by default under `JsonData::enforceMap()`. Sites that keep the 1.x behaviour declare `additional(true)`, or don't declare a schema.

`JsonData::fill()` does nothing for a model without a schema.

### Locales

The locales of translatable nodes, and the default one, come from the `LocaleResolver` bound in the container. The package binds `ConfigLocaleResolver`, which reads its config:

| Config | Default | |
|---|---|---|
| `json-data.locales` | `null`: `[app.locale]` | The locales |
| `json-data.default_locale` | `null`: `app.locale` when it is one of the locales, else the first one | The locale a string goes into |

Publish the config with `php artisan vendor:publish --tag=json-data-config`. An application, or a package, binds its own resolver instead, as laravel-folklore does to read `site.locales`:

```php
$this->app->bind(LocaleResolver::class, SiteLocaleResolver::class);
```

The locales are read when a translatable value is filled, and when a schema with a translatable `extract()` is compiled, once per schema.

### Validation rules

`Json::rules(Model $model, ?string $attribute = null): array` compiles the schema of a JSON attribute, or of every attribute of the model that has one, into Laravel validation rules on the keys of the flat input that `JsonData::fill()` reads ([#15](https://github.com/folkloreinc/laravel-json-data/issues/15)). They are Laravel's rules, and two rule objects of the package, so they need nothing else:

```php
class UpdateOffer extends FormRequest
{
    public function rules(): array
    {
        return [
            'handle' => ['required', 'string'],
            ...Json::rules($this->route('offer'), 'data'),
        ];
    }
}

JsonData::fill($offer, $request->validated());
```

| Node | Rules at its key |
|---|---|
| `string()` | `string`, `min`, `max` (length), `regex` from `pattern()` |
| `integer()`, `number()` | `integer` or `numeric`, `min`, `max` |
| `boolean()` | `boolean` |
| `date()` | `date_format:Y-m-d` |
| `datetime()` | `date_format` of ISO 8601, with an offset or `Z`, and with or without milliseconds |
| `enum()` | `Rule::enum()` for a backed enum, `Rule::in()` for a list of values |
| `reference()` | `Reference`: a model, a reference (`{key}://{identifier}`) or an identifier must be a model of the key's model, which the handler resolves (`resolveMany()`) and allows (`allows()`) the model to refer to. A reference of another key of the same model is accepted, as the cast accepts it. Other values, such as files, are left to the handler, which prepares them when the model is saved |
| `object()` | `array`, or `array:` with its properties when it is `additional(false)`; each property at `{key}.{property}` |
| `list()` | `array`, `list`, `min`, `max` (length); its items at `{key}.*` |
| `map()` | `array`, `min`, `max` (number of keys); its values at `{key}.*` |
| `document()` | `array` |
| `any()` | None: the key is listed, so that `validated()` keeps it |
| `union()` | `array`, and `Union`: the discriminator is one of the variants, and the object is checked with the rules of its variant, at their own keys ([Unions](#unions)) |

- **The keys** are those of [Filling](#filling): the root properties by name, or by their `input()` name, and a nested object's properties under its key (`seo.title`). A nested node with an `input()` name has rules at both keys.
- **`required()`** asks for the key when the model doesn't exist yet. A stored model keeps the paths the input doesn't give, so there, and for a node with a `default()`, which `fill()` writes, it only refuses an empty value (`sometimes`, `required`). A required property of an object is required with its object (`required_with:seo`); a nested node with an `input()` name at one of its two keys (`required_without`). The items of a list or a map replace the stored ones, so their required properties are always required.
- **`nullable()`** adds `nullable`. Without it, `null` is refused, except for `any()`.
- **A translatable node** takes a string, which goes into the default locale and is checked with the node's rules, or an object keyed by locale, whose keys must be locales and whose values are checked at `{key}.*`, where `null` is accepted (`Translatable`).
- **The model** is the one the input fills: its schema is built on the instance, whether it exists decides what `required()` means, and it is the owner whose references `allows()` checks. Give a new instance for a form that creates a model.
- **References resolve together**: when a validator checks its first value, a `Reference` rule resolves the identifiers of every value it checks in that validator, those of a list (`gallery.*`) included, with one `resolveMany()` per key, not one per value. `allows()` is checked for each value, and each value that doesn't resolve fails at its own key ([#65](https://github.com/folkloreinc/laravel-json-data/issues/65)). The variant of a union is checked with a validator of its own for each object, so the references of a list of union objects resolve with one query per object and key.
- Unknown keys at the root of the input are refused by `JsonData::fill()` ([Filling](#filling)), not by the rules: a form request ignores the keys it has no rule for.
- The rules are an array: a form request replaces the rules of a key, for instance for a handler that takes values the `Reference` rule refuses, such as URLs.
- An attribute without a schema has no rules.

### Validating on save

`validatesOnSave()` on the root of a schema validates the attribute's stored value against the schema whenever the model is saved, whatever code saves it: `fill()`, a raw assignment (`$offer->data = [...]`), an import or a job ([#16](https://github.com/folkloreinc/laravel-json-data/issues/16), [decisions/0023](decisions/0023-validating-on-save.md)). A refused value throws Laravel's `ValidationException`, and the model isn't saved:

```php
public function jsonDataSchema(string $attribute): ?ObjectType
{
    return Json::object([
        'title' => Json::string()->translatable()->required(),
        'quantity' => Json::integer()->min(1),
    ])->additional(false)->validatesOnSave();
}

$offer->data = ['quantity' => 0];
$offer->save();
// ValidationException: data.title is required, data.quantity must be at least 1
```

- **When:** in the cast's `saving` listener, before the pending values are prepared ([When the model is saved](#when-the-model-is-saved)), so a refused save has no side effect: no handler has ingested a file or created a row. It checks the attributes the save writes: every attribute with the option when the model is created, the dirty ones and those with pending values when it is updated. An attribute the save doesn't change isn't checked again.
- **What:** the stored value, with the pending values at their paths, with the rules of [Validation rules](#validation-rules) keyed by the attribute and the stored path (`data.title.fr`, `data.blocks.1.body`), and these differences: `input()` names don't apply; `required()` is always required, with or without a default, since the stored value has nothing to fall back on (`fill()` writes the defaults); a translatable value must be an object keyed by locales; a reference is checked for its form only: a reference of its key, a model of the key's model, or a value its handler prepares; a list or a boolean is refused. It isn't resolved, so a save doesn't query each reference, and a reference to a row deleted since doesn't refuse it. `allows()` is checked when the value is prepared, right after.
- **A value that can't be prepared** refuses the save with a `ValidationException` at its path (`data.prize`), instead of being written as `null`: an identifier that doesn't resolve, an object its handler doesn't take. The values stay pending, so the model can be saved once they can be prepared. Other values may have been prepared by then ([#61](https://github.com/folkloreinc/laravel-json-data/issues/61)).
- **Not checked:** saves without events (`saveQuietly()`, `withoutEvents()`), query-builder writes and `json-data:sync-references`, which run no `saving` listener.
- `validatesOnSave()` on a node that isn't the root is refused when the schema is compiled (`InvalidJsonData`).

### JSON Schema

`Json::toJsonSchema($model, 'data')` gives a JSON Schema (draft 2020-12) of a JSON attribute, and `->toJsonSchema()` the schema of any node, for API specs, front-end types, documentation and files written by hand or by a tool, such as seed files. It describes the **stored** value, the one the column and its seed files hold, not the flat input of `JsonData::fill()`:

| Node | JSON Schema |
| --- | --- |
| `string()`, `integer()`, `number()`, `boolean()` | `type`, with `minLength`/`maxLength`, `minimum`/`maximum` and `pattern`. A PHP pattern loses its delimiters, and its modifiers go in `x-pattern-modifiers`, which JSON Schema has no keyword for |
| `date()`, `datetime()` | `string` with the format `date` or `date-time` |
| `enum()` | `enum` with the values stored |
| `reference()`, `relation()` | a `string` matching `^{key}://.+$`, or `^(?:{key}\|{other})://.+$` when other keys are mapped to the same model, which the cast and the rules keep; any key for a `relation()` without one. With `x-reference: {key, relation}` |
| translatable | an object keyed by the locales of the [`LocaleResolver`](#locales), or by those given to `toJsonSchema()`, with `x-translatable: true` |
| `object()` | `properties`, `required` for its `required()` properties, `additionalProperties` as `additional()` |
| `list()`, `map()` | `array` with `items`, `object` with `additionalProperties`, and their bounds |
| `union()` | `oneOf` its variants, each with the discriminator's value as a `const`, and `x-discriminator` |
| `document()` | any value, with `x-document: true` and its `x-references` |
| `any()` | any value (`{}`) |

- **`nullable()`** adds `null` to the `type` or to the `enum`, else wraps the schema in `anyOf`.
- **`default()`** is written as it would be stored: an enum case as its value, a date as its string.
- **Reference paths** declared with `paths()` go in `x-paths`, by path.
- `required()` means here that the stored object has the property: [`Json::rules()`](#validation-rules) checks a form's input, where a stored model keeps the paths the input doesn't give.
- The schema is compiled first, as for the rules: a schema `Json::rules()` refuses is refused here too.

## Declaring paths

For a model without a schema, the declarations hook gives, for each cast column of a model, its reference paths and the paths copied into columns. A path maps to a relation name, or to an array of options:

```php
JsonData::declareUsing(fn (Model $model, string $attribute, mixed $value, array $attributes) => match (true) {
    $model instanceof Brand && $attribute === 'images' => [
        'references' => [
            'logo' => 'medias',
            'favicon' => 'medias',
            'gallery.*' => 'medias',
        ],
    ],
    $model instanceof Game => [
        'references' => [
            'image.*' => 'medias',
            'prizes.*.prize' => ['relation' => 'prizes', 'key' => 'prize'],
        ],
        'columns' => ['title.fr' => 'title_fr'],
    ],
    default => null,
});
```

This is the shape of laravel-folklore's 1.x `getJsonDataRelations()` and `getJsonDataColumnExtract()`, which its adapter passes as they are.

### Paths

| Pattern | Matches |
|---|---|
| `logo`, `share.image` | That exact path |
| `*` | One segment: `gallery.*` matches `gallery.0`, `image.*` matches `image.fr` |
| `**` | Any number of segments, at any depth: `body.**` matches every value under `body` |

Every other character matches itself: a key such as `size[w=h]` or `a|b` is a segment like any other.

`**` exists in the 1.x path matcher, but is neither tested nor documented. 2.0 defines it for documents where references can be at any depth, such as ProseMirror JSON. Under `**`:

- on read, only strings that parse as a reference **with a mapped key** whose model is the relation's related model are resolved. Any other string, a URL in particular, is left alone;
- on write, a model or an entity is serialized; a reference is kept; every other value (arrays, scalars, other strings) is left as is, and arrays are walked into;
- the default handler's `prepare()` is not called on identifiers, since a bare string or number deep in a document is not a reference.

A path joins keys with dots, so it can't address a key that has a dot or a star, such as a [map](#nodes) keyed by domain (`example.com`) or the key `*`. On write, a value that a reference path reaches through such a key is refused with `InvalidJsonData`, which names its path; a key with a dot under a map that holds no reference, or under `**`, is kept as is. Stored data with such keys, written raw, keeps them, and the references under them are not resolved, synced or listed ([#59](https://github.com/folkloreinc/laravel-json-data/issues/59)).

#### Conditions

A path can apply only to some values, such as the objects of one variant of a [union](#unions). Its conditions are data beside the path, in the `when` option of its declaration, not part of the path:

```php
'blocks.*.media' => [
    'relation' => 'medias',
    'when' => [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image', 'gallery']]],
],
```

- `at` is a pattern of the first segments of the path: the condition checks the value there. `blocks.*.media` with a condition at `blocks.*` matches `blocks.0.media` when `blocks.0.type` is `image` or `gallery`.
- `key` is a key of that value, and `in` the values it may have: strings or integers, compared as strings. A value that is missing, or that isn't a string or an integer, doesn't match.
- Every condition must be met. A schema gives one per union the path is under, outermost first.
- A condition that can't apply is refused with `InvalidJsonData`, when the declarations are read: an `at` that isn't the first segments of the path, an `at` with `**` in any of its segments (`x**` too), which has no fixed position, an empty key, or no values.

`Folklore\JsonData\PathPattern` matches declared paths against data, as the cast does, for code that walks the references of a value itself:

```php
use Folklore\JsonData\PathPattern;

$pattern = new PathPattern('blocks.*.media', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]]);
$pattern->matches('blocks.0.media', $data); // true when blocks.0.type is image

PathPattern::matching(['logo', $pattern, ['path' => 'gallery.*', 'when' => []]], $data);
// ['logo', 'blocks.0.media', 'gallery.0', 'gallery.1'], in the order of the data
```

`PathPattern::from()` takes a path, an array (`['path' => …, 'when' => […]]`, an entry of the `patterns` of [`referencePaths()`](#reading-the-declared-paths)) or a pattern, and `toArray()` gives the array back. `matching()` takes any of them, walks models and collections in the data as their arrays, and returns each matching path once.

### Options

| Option | Status | Meaning |
|---|---|---|
| `relation` | Kept | The relation to sync, and the fallback key. A callable is still accepted, deprecated |
| `key` | **New** | The key to write. Must be mapped, and its model must be the relation's related model. A path with a `key` and no `relation` is resolved and listed but not synced, as `Json::reference()` without a relation ([References](#references)) |
| `using` | **New** | A handler class for this path only, instead of the key's handler |
| `sync` | Kept | `false` to not sync this path, or a callable `fn (Relation $relation, array $ids, array $options)` |
| `delete` | Kept | Delete the related rows that are no longer referenced, before syncing. Only on a relation that owns its rows ([Syncing](#syncing)); `deletesUnreferenced()` in a schema |
| `skip` | Kept | A callable that skips a value, on read and on write |
| `lazy` | Deprecated | 1.x: resolve only if the relation is loaded. Batch resolution makes it unneeded ([below](#batch-resolution)); kept with its 1.x meaning until 3.0 |
| `get`, `set`, `before_set` | Deprecated | Per-path callables. Kept, run before the handler, until 2.0 |
| `callbacks` | **New** | A resolver of `get`, `set` and `before_set` for a path that doesn't give them: `fn (string $name, string $relationName, Model $model): ?callable` |
| `when` | **New** | The [conditions](#conditions) the path applies under, such as the variant of a union: a list of `['at' => …, 'key' => …, 'in' => […]]` |
| `properties` | **New** | The names of the properties a reference keeps beside its `id`, as `Json::reference()->properties()` writes them: a value that gives one of them is stored as `{"id": "{key}://{identifier}", …}`, and the `id` is prepared at its own path ([References](#references)). Not applied under `**` |

Any other option is ignored, not refused: 1.x declarations carry options of their own, which an adapter passes through.

The string-keyed static macros of 1.x (`JsonDataCast::macro('medias:get', …)`, `'App\Models\Game:medias:before_set'`) are laravel-folklore's: its `Folklore\Eloquent\JsonDataCast` keeps them, and its adapter passes them through `callbacks`, so a macro for a relation applies to the paths declared with that relation, before its handler. This package's cast has no macros.

## Reading the declared paths

`JsonData::referencePaths($model, 'data')` returns the reference paths declared for a JSON attribute, from its schema or else from the [declarations hook](#declaring-paths), for code that walks the references of a value itself, such as a repository that prepares its values before saving them. It doesn't expose the compiled declarations: one entry per relation and key, in the order they are declared, with the [path patterns](#paths) of its references.

```php
JsonData::referencePaths($offer, 'data');
// [
//     ['relation' => 'medias', 'key' => 'medias', 'paths' => ['image.*', 'blocks.*.media'], 'patterns' => [
//         ['path' => 'image.*', 'when' => []],
//         ['path' => 'blocks.*.media', 'when' => [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]]],
//     ]],
//     ['relation' => 'prizes', 'key' => 'prize', 'paths' => ['prizes.*.prize'], 'patterns' => [
//         ['path' => 'prizes.*.prize', 'when' => []],
//     ]],
// ]

// The paths of a value that the declarations match, with their conditions
PathPattern::matching(array_merge(...array_column(JsonData::referencePaths($offer, 'data'), 'patterns')), $data);
```

- `paths` are the plain [path patterns](#paths), each once, whatever their conditions: under a [union](#unions), they match the objects of every variant. `patterns` gives each path with its [conditions](#conditions) (`when`, empty when it has none), as data that `PathPattern` reads: match them with `PathPattern::matching()` to get the paths the cast reads and writes. A path can appear in more than one pattern, when variants declare it with different options.

- `relation` is the relation the references are synced to. It is `null` for a reference without one (`Json::reference()` without `relation()`, a declaration with a `key` only) and for a relation given as a callable, which names it per value.
- `key` is the key declared for the paths. It is `null` when the declaration doesn't name one (`Json::relation()`, a 1.x declaration): the references are then written with the first key mapped to the relation's model, or else with the relation's name.
- The paths of a relation and key are grouped, whatever their other options.
- The declarations hook is given the attribute's stored value, or the value passed as the third argument, for declarations that depend on the value: `JsonData::referencePaths($model, 'data', $data)`.
- An attribute that isn't cast with `JsonDataCast` throws an `InvalidArgumentException`; one that nothing declares has no paths (`[]`).

## Writing

Writing happens in two steps: `set()` sorts the values when they are assigned, and the values that need preparing are turned into references when the model is saved ([decisions/0013](decisions/0013-defer-prepare-until-saving.md)).

### When a value is assigned

`set()` looks at each value at a declared path:

1. `skip` and the deprecated callables (`before_set`, `set`, macros) run first, in `set()`, as in 1.x.
2. **A reference is kept as is** when its key is mapped to the relation's related model, or, without a map, when its key is the relation's name. It is never prefixed twice (fixed in 1.1.8, [#62](https://github.com/folkloreinc/laravel-folklore/pull/62)). A reference written by another key of the same model (`medias://12` where the relation now writes `media://`) is kept too: the rewrite command converts it ([below](#rewriting-references)).
3. `null` is written as `null`. A list at a path that isn't a wildcard is left as is, as in 1.x.
4. **Any other value is pending**: a model, an entity, an identifier, a file, a URL. The cast keeps it on the model, by column and path, and doesn't call the handler yet. In the raw attribute, the path keeps the reference stored before, or `null`, so the raw attribute always holds valid stored data.

A model, or a value that the [unwrappers](#unwrapping-values) turn into one, at a path that declares no reference is refused with `InvalidJsonData`, which names its path: nothing would prepare it, and it would be stored as its whole array. This covers a model in a union's object without a discriminator, or with one that isn't a variant ([#60](https://github.com/folkloreinc/laravel-json-data/issues/60)).

The value is walked once for its paths, whatever the number of declared paths ([#64](https://github.com/folkloreinc/laravel-json-data/issues/64)). A model in it is a value at its path, prepared as a whole: its attributes aren't read as an array, nor matched by the paths under it. A collection is walked as its items. A path under a value that an earlier path replaced, such as the `id` of an object written as a reference, is no longer visited.

Until the model is saved, reading the column returns pending values as they were assigned.

### When the model is saved

On the model's `saving` event, for each pending value:

1. The handler's `prepare()` turns it into a model: a model, an entity, a reference, an identifier, or, for media, a file or a URL, which it ingests.
2. The handler's `allows()` checks that the owner may refer to it. A refusal throws `ReferenceNotAllowed`.
3. The reference is built with the **write key**: the relation's `key` option, else the first key mapped to the related model (as `getMorphClass()` picks the first morph map entry), else the relation's name. The identifier comes from the key's column. It is written into the raw attribute, before the query runs.

A value that can't be prepared throws `InvalidJsonReference` under `enforceMap()`. Without it, the value is written as `null`, as in 1.x, and a deprecation is logged. On an attribute whose schema [`validatesOnSave()`](#validating-on-save), it throws a `ValidationException` at its path instead, in both cases. An exception thrown while preparing stops the save: nothing is written.

**The values of a key are looked up together** when their handler implements `LooksUpReferencesTogether` ([Handlers](#handlers)): the pending values of an attribute that share a relation, a write key and a handler are all known to it while they are prepared. Each value is still prepared with `prepare()`, then `allows()` is checked for it, in their order, so nothing is prepared after a value that is refused. The default handler looks up the identifiers and references they hold with one `resolveMany()` per key, the first time it looks one up, so saving a gallery of 100 media identifiers runs one query to find them, not 100 ([#65](https://github.com/folkloreinc/laravel-json-data/issues/65)). A handler without it looks each value up on its own, as before.

- The cast registers its `saving` listener for a model class once per event dispatcher, the first time a model of that class has a pending value or is saved with events, whichever comes first: the service provider listens to the `saving` event of every model class for that, and skips the classes without the cast ([#37](https://github.com/folkloreinc/laravel-json-data/issues/37)). Models need no trait, so upgraded sites declare nothing.
- Listeners and observers that the model registers when it boots run first, as do those registered before a model of its class is first assigned a JSON value or saved, so the attributes they set (a tenant, an owner) are known to `prepare()`. Attributes set in `creating` are not: it fires after `saving`.
- A model saved without events (`saveQuietly()`, `withoutEvents()`) doesn't prepare its pending values: their paths keep their stored references, and the values stay pending until the next save with events.

### When the save fails afterwards

`prepare()` can ingest a file, and the save can still fail after `saving`: the query, the sync of relations, or a later listener. The media would then exist without a usage.

- laravel-folklore's repositories run `saveData()` in a database transaction (in 1.x, only the `Pages` and `Blocks` repositories did). When it rolls back, the media row created by `Mediatheque::ingest()` rolls back with it, and the mediatheque doesn't run its pipeline, which it dispatches only after the commit. The stored file is left without a media; the mediatheque's deferred file cleanup is to delete it ([laravel-mediatheque 2's roadmap](https://github.com/folkloreinc/laravel-mediatheque/blob/v2.x/docs/roadmap.md), "Protected playback").
- A model saved outside a transaction (`$model->save()` in application code) can leave a media without a usage, which nothing prunes (laravel-folklore's [decision 0019](https://github.com/folkloreinc/laravel-folklore/blob/v2.x/docs/decisions/0019-media-of-failed-saves.md)). Save it in a transaction to avoid it:

  ```php
  DB::transaction(fn () => $model->save());
  ```

### Partial updates

`JsonData::fill()` merges its input into the stored value ([Filling](#filling)). A repository that merges an update into the current value of the column takes it from `JsonData::withUnresolvedReferences($model, $attribute)`, as laravel-folklore's do. References that don't resolve (a lazy relation that isn't loaded, a related row that is gone, a reference the owner may no longer read) are put back before the merge, so that writing the value back doesn't replace them with `null`. This is the 1.1.8 behaviour ([#63](https://github.com/folkloreinc/laravel-folklore/pull/63)), kept.

## Reading

`get()` returns the decoded value with each reference replaced by its model, or by `null` when it doesn't resolve, as in 1.x. Entities keep reading resolved models from it.

- **On read, any mapped key whose model is the relation's related model is accepted**: in a relation to media, `medias://12` and `media://med_…` both resolve.
- A mapped key that points to another model is an error: `InvalidJsonReference`.
- A string at a declared path whose key is neither mapped nor, without a map, the name of the relation, is not a reference: it is returned as is. In 1.x, a URL or a reference of another relation stored at a reference path was taken for an id.
- The resolved model is checked with the handler's `allows()`. A refused model reads as `null`, and its reference is kept on the next write.

### Stored references

`JsonData::stored($model, 'body')` returns the decoded value of a JSON attribute as it is stored, with its references as `{key}://{identifier}` strings instead of models ([#88](https://github.com/folkloreinc/laravel-folklore/issues/88)). APIs and front ends that read references get them without serializing whole models, and an entity can expose both forms:

```php
public function body(): ?array
{
    return JsonData::stored($this->getModel(), 'body'); // for the resource: `media://med_…`
}

public function bodyMedia(): array
{
    return $this->getModel()->body['media'] ?? [];    // for the code: the resolved models
}
```

- A value assigned to a reference path and not saved yet reads as the reference stored before at its path, or `null`, until the model is saved: it is only prepared when the model is saved ([decisions/0013](decisions/0013-defer-prepare-until-saving.md)).
- `JsonData::stored($model, 'body', withPending: true)` reads those values as they were assigned, at their paths: what `JsonData::fill()` merges its input into, for code that merges into the value the same way.
- Every reference reads as stored, whether it resolves or not, and under recursive paths (`**`).
- An attribute that isn't cast with `JsonDataCast` throws an `InvalidArgumentException`. An empty one reads as `null`.

`getAttributes()` gives the raw JSON string. Serializing the resolved value sends whole models instead of references.

### Memoization

The resolved value is memoized per model and attribute: a second read of `$model->data` returns it without decoding the JSON or matching the declared paths again ([#86](https://github.com/folkloreinc/laravel-json-data/issues/86)). Laravel keeps the result of a class cast only when it is an object, so the cast keeps its own. The value is resolved again when:

- the raw attribute or any other attribute of the model changes: `set()`, `fill()`, `refresh()` with a changed row, `setRawAttributes()`;
- a relation of the model is loaded, set or unset (`load()`, `setRelation()`, `refresh()`), since references of unmapped keys resolve through them;
- the model is saved, or its references are loaded (`JsonData::load()`) or synced.

The resolved models are memoized too, by the raw attribute: they are found again without a query while it is the same.

- Values assigned and not saved yet are put back on each read, until the model is saved.
- The memo is kept per model instance: another instance of the same row, or a clone, resolves its own value.
- A declaration with a getter (`get`, or a 1.x macro through `callbacks`) resolves the value on every read, since a getter may read anything. Other callables of a declaration (`skip`, a callable `relation`) and the declarations hook are expected to depend only on the model and the value: one that reads something else, such as a static setting, isn't called again until the value is resolved again.
- The models in the value are shared objects: a change made to one of them shows in the next read.

### Batch resolution

Resolving the references of one model loads them with **one query per key** of each JSON attribute, not one per reference.

The references of a whole collection resolve together, with one query per key of each JSON attribute for the whole collection:

```php
JsonData::load($games);                          // every cast column
JsonData::load($games, ['data']);                // some columns

$repository->withJsonReferences()->get($query);  // in a repository
```

`JsonData::load()` reads the references of every model, groups them by model class, JSON attribute, key and handler (a path's `using` option), calls each handler's `resolveMany()` once per group, checks `allows()` for each owner, and seeds each model's memoized value. The relations of unmapped keys are eager-loaded on the collection (`loadMissing()`), `lazy` ones included. A model of the collection read afterwards doesn't query again.

- A group is one `ReferenceContext`, whose attribute and owners' class are those of its references: a key read in two JSON attributes, or by two model classes, is two queries.

A key that isn't mapped resolves as in 1.x, through the owner's relation of the same name, so only the rows attached to the owner resolve ([decisions/0016](decisions/0016-scope-of-unmapped-keys.md)). A mapped key resolves by its column through its handler, and `allows()` scopes it.

The models that the references resolve to have their own JSON data, which the load doesn't resolve: in pages that hold blocks that hold blocks and media, each block would resolve its own references when its data is read, one query per block and key. A depth loads them too, one level at a time ([#24](https://github.com/folkloreinc/laravel-json-data/issues/24)):

```php
JsonData::load($pages, depth: 3);  // the pages' blocks, the blocks' blocks, and their media
```

- Each level loads the models that the previous one resolved to, every JSON attribute of theirs (the attributes given apply to the first level only), with one query per model class, JSON attribute and key for the whole level, and the relations of unmapped keys eager-loaded on it.
- A model already loaded by an earlier level isn't loaded again, so a reference back to a parent doesn't loop. A model reached through two paths is two instances, both loaded.
- `depth: 1`, the default, loads the given models only. 1.x sites eager-loaded those levels through their pivots (`with('blocks.blocks.medias')`); the depth replaces that.

## Handlers

A handler is attached to a **key**, not to a relation name: preparing and resolving a value depend on what it points to, while syncing depends on the kind of relation, which the cast handles.

```php
namespace Folklore\JsonData\Contracts;

interface ReferenceHandler
{
    /**
     * Turn what forms and seeders give into a model: a model, an entity, a reference,
     * an identifier, a file… Null when the value is not something this handler takes.
     */
    public function prepare(mixed $value, ReferenceContext $context): ?Model;

    /**
     * @param  list<string>  $identifiers  Values of the key's identifier column
     * @return array<string, Model>  Keyed by identifier; unresolved ones are left out
     */
    public function resolveMany(array $identifiers, ReferenceContext $context): array;

    /**
     * Whether the owner may refer to this model. Checked on write (an error) and on read
     * (the reference reads as null).
     */
    public function allows(Model $resolved, ReferenceContext $context): bool;
}
```

`ReferenceContext` is a readonly object with the operation (`ReferenceOperation::Read` or `Write`), the key and its target (`JsonReference`: model, column, handler), the owners' class, the owner model (null in a batch of several owners), the JSON attribute, the declared path (null in a batch of several paths) and the relation name.

The #56 design passed references to `resolveMany()`. It takes identifiers with the context, so that a handler doesn't parse what the cast has already parsed, and so that `MediaReferences` can serve two keys with different columns. Settled in laravel-folklore 2.0.0-alpha.1.

A handler may also implement `Folklore\JsonData\Contracts\LooksUpReferencesTogether`, to look up the pending values of a key together when the owner is saved ([When the model is saved](#when-the-model-is-saved)). It is optional, so that `ReferenceHandler` keeps its three methods:

```php
interface LooksUpReferencesTogether
{
    /**
     * @param  array<string, mixed>  $values  By path in the attribute (`gallery.0`)
     * @param  Closure(): TResult  $prepare  Prepares the values, one by one
     * @return TResult  What `$prepare` returns
     */
    public function lookingUpTogether(array $values, ReferenceContext $context, Closure $prepare): mixed;
}
```

The handler calls `$prepare` once. While it runs, the cast prepares each value with the handler's `prepare()` and checks `allows()` right after it, so the handler knows every value when it looks the first one up. Only the lookup is grouped: it must have no other effect, and a handler that creates models (an upload) does so in `prepare()`, which isn't called after a refused value. The context has no path; each value's path is its key in `$values`.

### Default handler

`Folklore\JsonData\ModelReferences`.

Used by every key mapped without a handler, and by unmapped keys when a value is written.

- `prepare()` takes a model of the key's model, an entity (`ToEntity`, `Entity`), a reference of an accepted key, or an identifier (a string or an integer). Anything else returns `null`.
- `resolveMany()` is one `whereIn()` on the key's column, through the related model's query, so its global scopes (soft deletes, a tenant scope) apply.
- `lookingUpTogether()` (`LooksUpReferencesTogether`) keeps the values while they are prepared. The first time `prepare()` looks up an identifier or a reference (`find()` and `fromReference()`, through `lookUp()`), those of every value are resolved together, with one `resolveMany()` per key. An identifier that isn't found that way is looked up on its own: the database may find a row under another spelling than the one its column stores (`01` for `1`, another case under a case-insensitive collation), which `resolveMany()` can't map back, so each identifier that doesn't exist costs one more query. On a column that isn't unique, `resolveMany()` keeps the first row of an identifier, as `first()` does. A subclass that overrides `prepare()` looks values up in turn, and one that looks them up in its own methods can call `lookUp($context, $key, $target, $identifier)`.
- `allows()` returns `true`.

Applications extend it rather than implement the contract from scratch.

### Overriding

- A key's handler is set in the registry (`->using(Handler::class)`).
- A path can use another handler (`'using' => Handler::class`).
- Handlers are resolved from the container, so their dependencies are injected.

## Syncing

After the model is saved, the references at each relation's paths are synced to that relation, as in 1.x, by the kind of relation. The cast does it in a `saved` listener, registered with its `saving` one, so a model is synced however it is saved: `$model->save()`, `create()`, a factory, a seeder, an application repository, or laravel-folklore's base repository ([#97](https://github.com/folkloreinc/laravel-folklore/issues/97)). 1.x only synced in the base repository.

- Only the relations declared in the JSON attributes that changed are synced. A relation gathers its references from every JSON attribute of the model.
- A JSON attribute written raw (`setRawAttributes()`, to update one key without resolving the others) is synced like any other when the model is saved with events, whatever ran before in the process ([#37](https://github.com/folkloreinc/laravel-json-data/issues/37)).
- What changed is recorded when the model is being saved, in the cast's `saving` listener, not read with `isDirty()` in `saved`: a `saved` listener that runs before the cast's and saves the model again, such as eloquent-sluggable's with `sluggableEvent()` set to `saved`, would have made the attributes clean ([#22](https://github.com/folkloreinc/laravel-json-data/issues/22)).
- A model saved without events (`saveQuietly()`, `withoutEvents()`) isn't synced, nor are rows written another way (raw SQL, imports). `JsonDataCast::syncRelations($model)` syncs one, and `json-data:sync-references` syncs the stored rows ([Syncing stored rows](#syncing-stored-rows)).
- laravel-folklore's base repository doesn't sync a second time.


| Relation | Sync |
|---|---|
| `BelongsToMany`, `MorphToMany`, `MorphedByMany` | `sync()` with the referenced identifiers |
| `BelongsTo` | `associate()` the first one, or `dissociate()`; the foreign key is saved (1.1.8, [#61](https://github.com/folkloreinc/laravel-folklore/pull/61)) |
| `HasMany`, `HasOne`, `MorphMany`, `MorphOne` | Rows without a parent are attached; a row of another parent stays there (1.1.8, [#64](https://github.com/folkloreinc/laravel-folklore/pull/64)) |

- Only references whose key resolves to the relation's related model count. References of several keys to the same model (`medias://` and `media://`) are synced together, by the related model's key.
- **Only the rows that exist are synced**: a reference whose model isn't found through the related model's query, global scopes included (a row that is gone, soft-deleted, or of another tenant), is left out of the sync, whatever its key's column ([#5](https://github.com/folkloreinc/laravel-json-data/issues/5)). It stays in the JSON, and `json-data:sync-references` reports it. Before, a reference by the related model's key was synced without being looked up, which wrote a pivot row to nothing, or failed on a foreign key. This costs a query per relation and key column on each sync.
- `sync => false` and a `sync` callable behave as in 1.x.
- **The `delete` option** (`deletesUnreferenced()` in a schema) deletes, before the sync, the rows of the relation whose keys the JSON no longer references, by the related model's key name. Only a relation that owns its rows takes it, a `HasOne`, `HasMany`, `MorphOne` or `MorphMany`: the sync of another one throws `InvalidJsonReference`, since deleting the rows of a `BelongsToMany` would delete the related models themselves, not the pivot rows, and those of a `BelongsTo` the parent. The rows are deleted with a query, as in 1.x, without model events: an application that needs the events deletes them itself. `json-data:sync-references --dry-run` reports the rows it would delete ([#26](https://github.com/folkloreinc/laravel-json-data/issues/26)).
- A relation declared at several paths takes the options of all its declarations (`sync`, `delete`): an option given at one path applies to the relation. When two declarations give an option different values, the first one wins ([#18](https://github.com/folkloreinc/laravel-json-data/issues/18)).
- Syncing doesn't call `refresh()` on the model anymore, nor does the base repository after it: it unsets the synced relations and the memoized values.

An application can sync a relation itself, instead of the sync by kind of relation, with `JsonData::syncUsing()` ([Hooks](#hooks)). laravel-folklore's medias module syncs the media into `laravel-mediatheque` 2's `medias_pivot`, which is also its usage graph, under the handle `json`, so that a media attached otherwise stays.

### Planning a sync

`JsonDataCast::syncRelations($model, $only, pretend: true)` writes nothing and leaves the model as it is: no relation is unset, no memoized value forgotten. It returns the plan of each relation, by name: a `Folklore\JsonData\SyncPlan`, a final, readonly object, with what a sync would change, read from the database:

| Property | |
|---|---|
| `relation` | The relation's name |
| `ids` | The keys of the referenced models, as a sync gives them to the relation |
| `sync` | `false` when the relation's `sync` option is a callable that syncs it itself |
| `attach`, `detach` | The keys a sync would add and remove, compared with the keys the relation holds (its pivot rows, the foreign key of a `BelongsTo`, the rows of a `HasMany`, or those a `JsonData::syncUsing()` callback says it has synced). A `HasMany` only attaches rows without a parent, and never detaches |
| `delete` | With the `delete` option, the related rows a sync would delete |
| `changed` | Whether a sync would change something. `null` when a `sync` callable, or a `syncUsing()` callback that can't say what it has synced, would sync the relation |
| `unresolved` | The references whose model isn't found through its query (`JsonReferenceEntry`, with their attribute, path and relation). They aren't synced |

Without `pretend`, a sync returns the same plans, with `relation`, `ids` and `sync`: `changed` is `null` and the lists are empty. Keys are compared as strings, as `sync()` compares them. Its constructor is `@internal`: the cast builds it, and it may get more properties.

## Reference listing

An API lists the references of a model, without resolving them:

```php
JsonData::references($brand);              // every cast column
JsonData::references($brand, ['images']);

// Collection<int, JsonReferenceEntry>: key, identifier, target, attribute, path, relation
```

It reads the stored value, not the resolved one, so it lists references that don't resolve too. `laravel-mediatheque` 2 uses it to keep its usage graph in sync, and laravel-folklore's `folklore:upgrade --check` to report keys that aren't mapped.

`JsonData::parse('media://med_01J…')` returns a `JsonReferenceEntry` (key, identifier, and the key's target, or none for an unmapped key without `enforceMap()`) or `null`, and `JsonData::reference($model)` builds the reference of a model with its first key. `JsonData::keysFor($model)` and `keyFor($model)` list the keys mapped to a model or one it extends.

## Rewriting references

```bash
php artisan json-data:rewrite-references --from=medias --to=media --dry-run
```

- Rewrites every reference with the key `--from` to the key `--to`, at the declared paths of every cast column of the models given by `--model` (repeatable), or of the models of `app/Models` and those added with `JsonReferencesRewriteCommand::discoverUsing()` (laravel-folklore adds its pages and blocks).
- Both keys must be mapped to the same model. Identifiers are converted in batches through the model (`medias://12` → `media://med_…` reads the `uid` of media 12).
- References that don't resolve are left as they are and reported.
- `--from-column` reads the identifiers of `--from` by another column than the one it is mapped by, for references a site wrote itself with a key it maps differently today: `--from=media --from-column=id --to=media` rewrites `media://12` (media 12, by id) to `media://med_…` (by uid). `--from` and `--to` may then be the same key. Only the identifiers that can be of that column are read (digits, for an integer key): the others, such as the `media://med_…` already written, are left as they are and reported apart ([#23](https://github.com/folkloreinc/laravel-json-data/issues/23)).
- With `--from-column`, an identifier that is also a value of the column `--from` is mapped by can't be told apart: `prize://2024`, where `prize` is mapped by `handle`, may be the prize with id 2024 or the one with the handle `2024`, written by the application or by a previous run. The command assumes that this column never holds such values: the references where it does are left as they are, counted as ambiguous and listed with their row, attribute and path, to be rewritten by hand, so that a second run changes nothing ([#72](https://github.com/folkloreinc/laravel-json-data/issues/72)).
- `--dry-run` reports what would change. The command works in chunks (`--chunk`, 500 rows), without model events or global scopes, and can be run again.
- It changes the references it rewrites and nothing else: a row keeps its `updated_at`, and the empty objects of its column stay `{}` ([#71](https://github.com/folkloreinc/laravel-json-data/issues/71)).
- It was `folklore:json-references:rewrite` in laravel-folklore and in this package's alpha 1 ([decisions/0022](decisions/0022-command-names.md)).

Without `--model`, the models of `app/Models` and of `discoverUsing()` that cast a JSON attribute with `JsonDataCast` are read, once each, in both commands. Among them ([#51](https://github.com/folkloreinc/laravel-json-data/issues/51)):

- a model is skipped when another of them extends it on the same table and connection, such as a package's `Page` that the site extends in `app/Models`: the rows are read with the declarations of the subclass, not twice, nor with the parent's ([laravel-folklore#133](https://github.com/folkloreinc/laravel-folklore/issues/133)). `-v` says which model is skipped, and for which. A subclass on a table of its own doesn't skip its parent;
- models that extend the same parent on its table, as with single table inheritance, are all kept, and the parent is skipped. The commands read rows without global scopes, so each of them reads every row of the table, the rows of the others too, with its own declarations: when they declare their references differently, give the one that knows every row with `--model`, or add only it with `discoverUsing()`;
- a model given twice is read once, and an abstract class isn't read.

The models given with `--model` are read as they are given, a parent and its subclass included.

`laravel-mediatheque` 2 planned a helper to rewrite JSON columns; this command is that helper.

## Syncing stored rows

```bash
php artisan json-data:sync-references --dry-run -v
php artisan json-data:sync-references --model='App\Models\Content'
```

The index that the relations are has to be rebuilt for rows written without model events: imports, `saveQuietly()`, raw SQL, rows that are never saved again, the data of an upgraded site ([#5](https://github.com/folkloreinc/laravel-json-data/issues/5)).

- Syncs the relations of the references stored in every cast column, as a save would ([Syncing](#syncing)), without saving the models and without model events or global scopes, for the models given by `--model` (repeatable), or for those of `app/Models` and of `JsonReferencesRewriteCommand::discoverUsing()`, as the rewrite command.
- Each row is planned first ([Planning a sync](#planning-a-sync)), and synced, in a transaction, only when its plan changes something, or has a relation it can't compare. **A second run changes nothing.**
- The relations a `JsonData::syncUsing()` callback syncs go through it, as on a save: laravel-folklore's media go into the mediatheque's usage graph under the `json` handle. Such a relation is compared only when the callback is given with a reader of what it has synced ([Hooks](#hooks)); otherwise it is synced on every run, and reported as not compared.
- It reports, by model, the rows read, the rows changed, the keys attached and detached, the rows synced by callbacks that can't be compared, and the references that don't resolve. With `-v`, it lists each change and each reference that doesn't resolve, with its row, attribute and path.
- `--dry-run` plans and reports, and writes nothing. It works in chunks (`--chunk`, 500 rows).

## Media references and repositories

Both are laravel-folklore's, on top of this package:

- its medias module maps the `media` (`media://med_…`, by uid) and `medias` (`medias://12`, by id) keys to the mediatheque's media, with its `MediaReferences` handler, which ingests files and URLs and checks the forms it accepts ([laravel-folklore's json-data.md](https://github.com/folkloreinc/laravel-folklore/blob/v2.x/docs/json-data.md#media-references));
- its repositories list their JSON columns (`$jsonAttributes`), merge updates into them, and load the references of their results with `JsonData::load()` (`withJsonReferences()`).

## Hooks

What the package doesn't know, an application or a package sets once, in a service provider:

| Hook | Given | laravel-folklore uses it for |
|---|---|---|
| `JsonData::declareUsing(fn (Model $model, string $attribute, mixed $value, array $attributes): ?array)` | The declarations of a column without a schema (an attribute whose `jsonDataSchema()` returns `null`, or a model without one): `references` and `columns`, as [above](#declaring-paths). The first callback that returns an array wins | Its 1.x declarations and macros |
| `JsonData::unwrapUsing(fn (object $value, ?JsonReference $target): mixed)` | A value that isn't a model, to turn into the model or the identifier it stands for. Returns the value unchanged when it doesn't know it. Asked last; a later call replaces it ([Unwrapping values](#unwrapping-values)) | Its entities (`HasModel`, `ToEntity`, `Entity`) |
| `JsonData::unwrapFirstUsing(fn (object $value, ?JsonReference $target): mixed)` | The same, asked before the other unwrappers: the last callback added first, then the one of `unwrapUsing()` | — |
| `JsonData::syncUsing(fn (Model $model, string $relationName, Relation $relation, array $ids): bool, ?fn (Model $model, string $relationName, Relation $relation): ?array)` | The relation of a model and the keys of the referenced models. Returns true when it synced them, instead of the cast. The second callback, optional, returns the keys it has synced for a relation, or `null` when it doesn't sync it, so that a sync can be planned ([Planning a sync](#planning-a-sync)) | The mediatheque's usage graph, under the `json` handle |
| `JsonReferencesRewriteCommand::discoverUsing(fn (): iterable)` | Model classes that the rewrite and sync commands look at by default | Its pages and blocks |
| A `LocaleResolver` bound in the container | The locales of translatable nodes ([Locales](#locales)) | `site.locales` |

### Across applications

The keys and the hooks belong to the application: `JsonData` keeps them in the container of the current application (`Container::getInstance()`), where the service provider binds them when it registers ([#56](https://github.com/folkloreinc/laravel-json-data/issues/56)). Set them in a service provider's `boot()`, which runs once per application:

- **Tests.** Each test boots a new application, which starts without keys or hooks, and its providers set them again: a hook is registered once per application, `JsonData::map()` keeps the order of the current application, and a key mapped to another target in one test doesn't conflict in the next. A hook that captures the application (`$this->app`) gets the one of its test. A test without an application of its own (a plain PHPUnit test) shares the container left by the previous test: call `JsonData::flush()` in its `setUp()`.
- **Octane and queue workers.** The application boots once, and its providers set the keys and hooks once: every request or job shares them, Octane's copy of the application for a request included. A key or hook set while handling a request stays for the following ones.
- **Several calls in one application** add to what is set: calling a hook again in the same application adds a second callback, and mapping a key again to the same target does nothing.

`JsonData::flush()` forgets the keys and the hooks of the current application, and the models of `discoverUsing()`, and turns `enforceMap()` off.

### Unwrapping values

A value at a reference path that isn't a model, a scalar or an array, such as an entity, is unwrapped into the model or the identifier it stands for before its handler prepares it, by the callbacks of `unwrapFirstUsing()`, then the one of `unwrapUsing()`. Each one returns the value unchanged when it doesn't know it, and the next one is then asked; the first that returns something else wins.

`unwrapUsing()` is a package's default, such as laravel-folklore's for its entities, which turns any entity into its model or its id. An application adds its own cases before it with `unwrapFirstUsing()`, without replacing it, whichever service provider boots first:

```php
// An entity from an external source, not saved yet: create its model
JsonData::unwrapFirstUsing(fn (object $value, ?JsonReference $target) => $value instanceof ExternalAuthor && ! $value->exists()
    ? app(Authors::class)->createFromSource($value)->getModel()
    : $value);
```

- The callbacks of `unwrapFirstUsing()` are asked from the last added to the first, so that the most specific case, an application's, comes before a package's. A later call to `unwrapUsing()` replaces only its own callback, and `unwrapUsing(null)` removes it.
- A value may be unwrapped more than once: when it is written under a recursive path (`**`), when it is prepared on saving, and by the `Reference` validation rule. A callback that creates a model creates it once, for instance by finding it first.

## From 1.x

| laravel-folklore 1.x | This package (laravel-folklore 2) | Until this package's 2.0 |
|---|---|---|
| Key = relation name | Key = registry entry; unmapped keys fall back to the relation of the same name | Fallback kept; off with `enforceMap()` |
| `relation://id` resolved with `$model->{relation}->find($id)` | Mapped keys resolved in batches by their handler; unmapped keys through the relation, as in 1.x | — |
| A string at a reference path that isn't a reference of the relation (a URL, `blocks://1` under a `medias` path) taken for an id: written `medias://https://…`, synced to the relation named in it | Not a reference: read as is; written `null` when the handler can't prepare it; not synced | — |
| Values turned into references in `set()` | References kept in `set()`; other values prepared on `saving` | The deprecated callables still run in `set()` |
| `JsonDataCast::macro('{relation}:get')`, `':set'`, `':before_set'`, per model or global | Handlers per key, `using` per path | Macros run in laravel-folklore, deprecated until its 3.0 |
| `get`, `set`, `before_set` options | Handlers | Run, deprecated |
| `lazy` | `JsonData::load()`, `withJsonReferences()` | Kept, deprecated |
| `**` undocumented | `**` specified | — |
| `getJsonDataRelations()`, `getJsonDataColumnExtract()` | `jsonDataSchema()` | Kept in laravel-folklore, through the declarations hook, until its 3.0 |
| `'credits.*.author' => 'authors'`: a relation, no key; unmapped keys through the relation | `Json::relation('authors')`, which compiles to the same declaration | — |
| `['relation' => 'uris', 'delete' => true]`: delete the rows no longer referenced | `Json::relation('uris')->deletesUnreferenced()`; only on a relation that owns its rows | — |
| Paths only, such as `'blocks.*.blocks.*.media' => 'medias'`, whatever the structure in between | `paths()` on `Json::any()`, an object, a list or a map | — |
| One JSON column per repository (`$jsonAttributeName`) | laravel-folklore's `$jsonAttributes` | Kept, deprecated |
| `$jsonAttributeFillable`, `$jsonAttributeExclude`: input keys into the column, in the base repository only; `'*'` stores every key that isn't fillable | `JsonData::fill()`, from the schema, for any code that saves the model; unknown keys refused under `additional(false)` | Kept in laravel-folklore for the models without a schema |
| A fake relation with `sync => false` for a reference that isn't a relation | `Json::reference()` without a relation | — |
| Synced by the base repository, after `saveData()` | Synced by the cast after any save with events | — |
| `syncRelations()` then `refresh()` | Relations and memoized values unset | — |

The characterization tests added in laravel-folklore 1.1.8 ([#60](https://github.com/folkloreinc/laravel-folklore/pull/60)) are the reference, and stay in laravel-folklore as the compatibility suite of its adapter. This package runs their cases on its own fixtures, through the declarations hook. Three of them change on purpose, as the breaking changes of laravel-folklore 2.0.0-alpha.1 say: a string at a reference path that isn't a reference of its relation is neither written nor synced as an id, a reference is synced only to the relation of its path, and a media reference resolves by its key before it is attached.
