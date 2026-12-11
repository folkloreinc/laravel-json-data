<?php

namespace Folklore\JsonData\Tests\Unit\Support;

use Folklore\JsonData\PathPattern;
use Folklore\JsonData\Support\Paths;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The path patterns of the cast's declarations (docs/json-data.md, "Paths").
 */
class PathsTest extends TestCase
{
    public function test_an_exact_path_matches_only_itself()
    {
        $data = ['logo' => 'medias://1', 'share' => ['image' => 'medias://2', 'title' => 'Share']];

        $this->assertSame(['logo'], Paths::matching(['logo'], $data));
        $this->assertSame(['share.image'], Paths::matching(['share.image'], $data));
        $this->assertSame([], Paths::matching(['missing'], $data));
    }

    public function test_a_wildcard_matches_one_segment()
    {
        $data = ['image' => ['fr' => 'medias://1', 'en' => ['nested' => 'medias://2']]];

        $this->assertSame(['image.fr', 'image.en'], Paths::matching(['image.*'], $data));
        $this->assertSame(['image.en.nested'], Paths::matching(['image.*.nested'], $data));
    }

    public function test_wildcards_match_the_items_of_lists()
    {
        $data = ['questions' => [
            ['choices' => [['image' => 'medias://1'], ['label' => 'B']]],
            ['choices' => [['image' => 'medias://2']]],
        ]];

        $this->assertSame(
            ['questions.0.choices.0.image', 'questions.1.choices.0.image'],
            Paths::matching(['questions.*.choices.*.image'], $data),
        );
    }

    public function test_a_recursive_wildcard_matches_every_path_under_it_branches_included()
    {
        $data = ['body' => ['type' => 'doc', 'content' => [['ref' => 'prize://a']]], 'title' => 'Quiz'];

        $this->assertSame(
            ['body.type', 'body.content', 'body.content.0', 'body.content.0.ref'],
            Paths::matching(['body.**'], $data),
        );
    }

    public function test_a_recursive_wildcard_doesnt_match_its_prefix_itself()
    {
        $this->assertSame([], Paths::matching(['body.**'], ['body' => 'text']));
    }

    public function test_the_rest_of_a_pattern_matches_literally()
    {
        $data = ['a.b' => 1, 'aXb' => 2, 'a+b' => 3, 'aab' => 4];

        $this->assertSame([], Paths::matching(['a.b'], ['aXb' => 1]));
        $this->assertSame(['a+b'], Paths::matching(['a+b'], $data));
        $this->assertSame('/^logo\.\(fr\)$/', Paths::expression('logo.(fr)'));
    }

    public function test_a_path_that_several_patterns_match_is_given_once()
    {
        $data = ['image' => ['fr' => 'medias://1', 'en' => 'medias://2']];

        $this->assertSame(['image.fr', 'image.en'], Paths::matching(['image.*', 'image.fr'], $data));
        $this->assertSame(['image', 'image.fr', 'image.en'], Paths::matching(['image.*', '**'], $data));
    }

    public function test_the_paths_of_several_patterns_with_conditions_come_in_the_order_of_the_data()
    {
        $data = [
            'blocks' => [
                ['type' => 'image', 'media' => 'medias://1', 'items' => [['type' => 'image', 'image' => 'medias://2'], ['type' => 'text', 'image' => 'medias://3']]],
                ['type' => 'text', 'media' => 'medias://4', 'items' => [['type' => 'image', 'image' => 'medias://5']]],
            ],
            'hero' => 'medias://6',
        ];
        $patterns = [
            'hero',
            new PathPattern('blocks.*.items.*.image', [['at' => 'blocks.*.items.*', 'key' => 'type', 'in' => ['image']]]),
            new PathPattern('blocks.*.media', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]]),
        ];

        $this->assertSame(['blocks.0.media', 'blocks.0.items.0.image', 'blocks.1.items.0.image', 'hero'], Paths::matching($patterns, $data));
        $this->assertSame(['blocks.0.media', 'blocks.0.items.0.image', 'blocks.1.items.0.image', 'hero'], Paths::matching($patterns, $data, Paths::all($data)));
    }

    public function test_candidates_are_the_paths_that_a_pattern_matches_whatever_its_conditions()
    {
        $data = ['blocks' => [['type' => 'text', 'media' => 'medias://1', 'title' => 'A'], ['type' => 'image', 'media' => 'medias://2']], 'hero' => 'medias://3'];
        $patterns = ['hero', new PathPattern('blocks.*.media', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]])];

        $this->assertSame(['blocks.0.media', 'blocks.1.media', 'hero'], Paths::candidates($patterns, Paths::all($data)));
        $this->assertSame([], Paths::candidates(['missing'], Paths::all($data)));
    }

    public function test_reducing_with_candidates_checks_the_conditions_on_the_data_so_far()
    {
        $data = ['blocks' => [['type' => 'text', 'media' => 'medias://1'], ['type' => 'image', 'media' => 'medias://2']]];
        $retype = new PathPattern('blocks.*.type');
        $media = new PathPattern('blocks.*.media', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]]);
        $reduce = function (?array $paths) use ($data, $retype, $media): array {
            $visited = [];
            // An earlier pattern changes the value that the condition of a later one reads
            $data = Paths::reduce([$retype], $data, fn ($data, $path, $type) => data_set($data, $path, $type === 'text' ? 'image' : 'text'), $paths);
            Paths::reduce([$media], $data, function ($data, $path) use (&$visited) {
                $visited[] = $path;

                return $data;
            }, $paths);

            return $visited;
        };

        $this->assertSame(['blocks.0.media'], $reduce(Paths::all($data)));
        $this->assertSame(['blocks.0.media'], $reduce(Paths::candidates([$retype, $media], Paths::all($data))));
    }

    public function test_a_path_on_which_the_expression_fails_doesnt_match()
    {
        $data = ['body' => ['a' => ['b' => ['c' => ['x' => 'medias://1']]]]];
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '1');
        ini_set('pcre.jit', '0');
        try {
            $paths = Paths::matching(['body.**.x'], $data);
            $matches = (new PathPattern('body.**.x'))->matches('body.a.b.c.x', $data);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertSame([], $paths);
        $this->assertFalse($matches);
        $this->assertSame(['body.a.b.c.x'], Paths::matching(['body.**.x'], $data));
    }

    public function test_the_keys_of_lists_and_of_objects_keyed_by_integers_are_kept()
    {
        $this->assertSame([0, 1], Paths::matching(['*'], ['a', 'b']));

        // 1.x renumbered the integer keys of branches: these were 0 and 1
        $this->assertSame([12, 40], Paths::matching(['*'], [12 => ['title' => 'a'], 40 => ['title' => 'b']]));
        $this->assertSame(['12.title', '40.title'], Paths::matching(['*.title'], [12 => ['title' => 'a'], 40 => ['title' => 'b']]));
    }

    public function test_empty_branches_are_leaves()
    {
        $data = ['gallery' => [], 'blocks' => new Collection];

        $this->assertSame(['gallery', 'blocks'], Paths::matching(['*'], $data));
        $this->assertSame([], Paths::matching(['gallery.*'], $data));
    }

    public function test_collections_and_arrayable_values_are_walked_as_arrays()
    {
        $model = new class implements Arrayable
        {
            public function toArray(): array
            {
                return ['id' => 12, 'name' => 'Folklore'];
            }
        };
        $data = ['image' => ['fr' => $model], 'blocks' => new Collection(['blocks://1'])];

        $this->assertSame(['image.fr.id', 'image.fr.name'], Paths::matching(['image.*.*'], $data));
        $this->assertSame(['blocks.0'], Paths::matching(['blocks.*'], $data));
        $this->assertSame([0], Paths::matching(['*'], new Collection(['a'])));
    }

    public function test_data_that_isnt_iterable_has_no_paths()
    {
        $this->assertSame([], Paths::matching(['*', '**'], null));
        $this->assertSame([], Paths::matching(['*'], 'medias://1'));
    }

    public function test_reduce_gives_each_matching_path_with_the_data_so_far()
    {
        $data = ['image' => ['fr' => 'medias://1', 'en' => 'medias://2'], 'title' => 'Quiz'];
        $calls = [];

        $result = Paths::reduce(['image.*'], $data, function (mixed $current, int|string $path, mixed $value) use (&$calls) {
            $calls[] = [$path, $value, $current['image']['fr']];
            data_set($current, $path, strtoupper($value));

            return $current;
        });

        $this->assertSame([
            ['image.fr', 'medias://1', 'medias://1'],
            ['image.en', 'medias://2', 'MEDIAS://1'],
        ], $calls);
        $this->assertSame(['image' => ['fr' => 'MEDIAS://1', 'en' => 'MEDIAS://2'], 'title' => 'Quiz'], $result);
    }

    public function test_reduce_visits_only_the_paths_of_the_data_it_is_given()
    {
        $visited = [];

        $result = Paths::reduce(['image.*'], ['image' => ['fr' => 1]], function (mixed $current, int|string $path) use (&$visited) {
            $visited[] = $path;
            data_set($current, 'image.en', 2);

            return $current;
        });

        $this->assertSame(['image.fr'], $visited);
        $this->assertSame(['image' => ['fr' => 1, 'en' => 2]], $result);
    }

    public function test_reduce_returns_an_array_when_nothing_matches()
    {
        $called = false;
        $reducer = function (mixed $current) use (&$called) {
            $called = true;

            return $current;
        };

        $this->assertSame([], Paths::reduce(['image.*'], null, $reducer));
        $this->assertSame(['title' => 'Quiz'], Paths::reduce(['image.*'], ['title' => 'Quiz'], $reducer));
        $this->assertFalse($called);
    }

    public function test_all_lists_every_path_with_its_branches_in_order()
    {
        $this->assertSame(
            ['image', 'image.fr', 'image.en', 'gallery', 'gallery.0', 'title'],
            Paths::all(['image' => ['fr' => 'a', 'en' => 'b'], 'gallery' => ['c'], 'title' => 'd']),
        );
    }

    public function test_given_paths_are_matched_instead_of_the_data()
    {
        $data = ['image' => new class implements Arrayable
        {
            public function toArray(): array
            {
                throw new LogicException('Walked');
            }
        }];

        $this->assertSame(['image'], Paths::matching(['image'], $data, ['image']));
    }

    public function test_reducing_with_given_paths_visits_the_data_as_it_was()
    {
        $data = ['image' => 'medias://1', 'title' => 'Hello'];
        $paths = Paths::all($data);
        // A reducer puts in a value that a flatten would walk as its array
        $data = Paths::reduce(['image'], $data, function ($data, $path) {
            data_set($data, $path, new class implements Arrayable
            {
                public function toArray(): array
                {
                    throw new LogicException('Walked');
                }
            });

            return $data;
        }, $paths);

        $visited = [];
        Paths::reduce(['**'], $data, function ($data, $path) use (&$visited) {
            $visited[] = $path;

            return $data;
        }, $paths);

        $this->assertSame(['image', 'title'], $visited);
    }

    /**
     * #59: a key with a dot or a star shifts the segments of a joined path, so no pattern
     * matches the value under it, and the path of a key `*` reads as a wildcard.
     */
    public function test_a_key_with_a_dot_or_a_star_isnt_addressed()
    {
        $data = ['cards' => ['a.b' => 'medias://1', '*' => 'medias://2', 'c' => 'medias://3']];

        $this->assertSame(['cards.*', 'cards.c'], Paths::matching(['cards.*'], $data));
        $this->assertSame(['medias://1', 'medias://2', 'medias://3'], data_get($data, 'cards.*'));
    }

    public function test_unaddressable_lists_the_values_a_pattern_reaches_through_a_key_with_a_dot_or_a_star()
    {
        $data = ['cards' => ['a.b' => 'medias://1', '*' => 'medias://2', 'c' => 'medias://3', 'd.e' => null]];

        $this->assertSame([['cards', 'a.b'], ['cards', '*']], Paths::unaddressable(['cards.*'], $data));
        $this->assertSame([], Paths::unaddressable(['other.*', 'cards.c'], $data));
    }

    public function test_unaddressable_follows_the_rest_of_the_pattern_and_its_conditions()
    {
        $data = ['blocks' => [
            'a.b' => ['type' => 'image', 'media' => 'medias://1'],
            'c.d' => ['type' => 'text', 'media' => 'medias://2'],
            'e.f' => ['type' => 'image', 'caption' => 'No media'],
            'g' => ['type' => 'image', 'media' => 'medias://3'],
        ]];

        $this->assertSame([['blocks', 'a.b', 'media']], Paths::unaddressable([new PathPattern('blocks.*.media', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]])], $data));
        $this->assertSame(
            [['blocks', 'a.b', 'media'], ['blocks', 'c.d', 'media']],
            Paths::unaddressable(['blocks.*.media'], $data),
        );
    }

    public function test_unaddressable_walks_arrayable_values_and_stops_at_a_recursive_wildcard()
    {
        $data = ['cards' => new Collection(['a.b' => ['image' => 'medias://1']])];
        $this->assertSame([['cards', 'a.b', 'image']], Paths::unaddressable(['cards.*.image'], $data));

        // Under `**`, any key is matched as a joined path: only the keys before it count
        $data = ['body' => ['x.y' => ['content' => 'medias://1']], 'pages' => ['a.b' => ['body' => ['text' => 'Hi']]]];
        $this->assertSame([], Paths::unaddressable(['body.**'], $data));
        $this->assertSame([['pages', 'a.b', 'body']], Paths::unaddressable(['pages.*.body.**'], $data));
    }

    /**
     * A model is a value at its path: reached at the end of a pattern, not walked by one
     * that goes on under it, nor by `**`.
     */
    public function test_unaddressable_reaches_a_model_at_the_end_of_a_pattern()
    {
        $model = new class extends Model
        {
            protected $attributes = ['id' => 1, 'title' => 'x'];
        };

        $this->assertSame([['cards', 'example.com']], Paths::unaddressable(['cards.*'], ['cards' => ['example.com' => $model]]));
        $this->assertSame([], Paths::unaddressable(['cards.*.title'], ['cards' => ['example.com' => $model]]));
        $this->assertSame([], Paths::unaddressable(['cards.*.**'], ['cards' => ['example.com' => $model]]));
    }
}
