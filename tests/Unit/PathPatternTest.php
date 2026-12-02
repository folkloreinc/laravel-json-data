<?php

namespace Folklore\JsonData\Tests\Unit;

use Folklore\JsonData\Exceptions\InvalidJsonData;
use Folklore\JsonData\PathPattern;
use Folklore\JsonData\Tests\TestCase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The public matcher of declared paths, with the conditions of unions beside them as data
 * (docs/json-data.md, "Paths", #58).
 */
class PathPatternTest extends TestCase
{
    public function test_a_condition_matches_only_the_values_whose_key_has_one_of_its_values()
    {
        $data = ['blocks' => [
            ['type' => 'card', 'video' => ['fr' => 'medias://1']],
            ['type' => 'video', 'video' => ['media' => 'medias://2', 'embed' => ['id' => '3']]],
            ['video' => ['fr' => 'medias://4']],
            ['type' => 7, 'video' => ['fr' => 'medias://5']],
            ['type' => true, 'video' => ['fr' => 'medias://6']],
        ]];
        $when = fn (array $in) => [['at' => 'blocks.*', 'key' => 'type', 'in' => $in]];

        $this->assertSame(['blocks.0.video.fr'], PathPattern::matching([new PathPattern('blocks.*.video.*', $when(['card']))], $data));
        $this->assertSame(['blocks.1.video.media'], PathPattern::matching([new PathPattern('blocks.*.video.media', $when(['video']))], $data));
        $this->assertSame(
            ['blocks.0.video.fr', 'blocks.3.video.fr'],
            PathPattern::matching([new PathPattern('blocks.*.video.fr', $when(['card', 7]))], $data),
        );
        $this->assertTrue((new PathPattern('blocks.*.video.fr', $when(['card'])))->matches('blocks.0.video.fr', $data));
        $this->assertFalse((new PathPattern('blocks.*.video.fr', $when(['card'])))->matches('blocks.2.video.fr', $data));
    }

    public function test_conditions_apply_at_their_segment_and_nest()
    {
        $data = [
            'hero' => ['type' => 'image', 'media' => 'medias://1'],
            'blocks' => [
                ['type' => 'stack', 'blocks' => [['type' => 'image', 'media' => 'medias://2'], ['type' => 'text', 'media' => 'x']]],
                ['type' => 'image', 'blocks' => [['type' => 'image', 'media' => 'medias://3']]],
            ],
        ];

        $this->assertSame(['hero.media'], PathPattern::matching([['path' => 'hero.media', 'when' => [['at' => 'hero', 'key' => 'type', 'in' => ['image']]]]], $data));
        $this->assertSame([], PathPattern::matching([['path' => 'hero.media', 'when' => [['at' => 'hero', 'key' => 'type', 'in' => ['text']]]]], $data));
        $this->assertSame(['blocks.0.blocks.0.media'], PathPattern::matching([new PathPattern('blocks.*.blocks.*.media', [
            ['at' => 'blocks.*', 'key' => 'type', 'in' => ['stack']],
            ['at' => 'blocks.*.blocks.*', 'key' => 'type', 'in' => ['image']],
        ])], $data));
    }

    /**
     * Keys and values of a condition are data, not parsed from the path: they need no
     * escaping.
     */
    public function test_the_keys_and_values_of_a_condition_are_any_strings()
    {
        $data = ['blocks' => [
            ['k.i=n|d' => 'a.b', 'x' => 1],
            ['k.i=n|d' => 'c|d', 'x' => 2],
            ['k.i=n|d' => 'e]f', 'x' => 3],
            ['k.i=n|d' => 'g h', 'x' => 4],
            ['k.i=n|d' => 'c', 'x' => 5],
        ]];

        $this->assertSame(
            ['blocks.0.x', 'blocks.1.x', 'blocks.2.x', 'blocks.3.x'],
            PathPattern::matching([new PathPattern('blocks.*.x', [['at' => 'blocks.*', 'key' => 'k.i=n|d', 'in' => ['a.b', 'c|d', 'e]f', 'g h']]])], $data),
        );
    }

    /**
     * #58: a path is plain, so `[`, `]`, `=` and `|` in a key match themselves.
     */
    public function test_brackets_and_bars_in_a_path_match_themselves()
    {
        $data = ['size[w=h]' => 'medias://1', 'a|b' => ['c' => 'medias://2'], 'size' => ['w' => 'medias://3']];

        $this->assertSame(['size[w=h]'], PathPattern::matching(['size[w=h]'], $data));
        $this->assertSame(['a|b.c'], PathPattern::matching(['a|b.*'], $data));
        $this->assertSame([], PathPattern::matching(['size[w=x]'], $data));
    }

    public function test_it_is_given_as_a_string_an_array_or_a_pattern()
    {
        $pattern = new PathPattern('blocks.*.media', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image', 3]]]);

        $this->assertSame(
            ['path' => 'blocks.*.media', 'when' => [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image', '3']]]],
            $pattern->toArray(),
        );
        $this->assertEquals($pattern, PathPattern::from($pattern->toArray()));
        $this->assertSame($pattern, PathPattern::from($pattern));
        $this->assertSame([], PathPattern::from('logo')->when);
        $this->assertTrue(PathPattern::from('body.**')->isRecursive());
        $this->assertFalse($pattern->isRecursive());
    }

    public function test_models_and_collections_are_walked_as_their_arrays()
    {
        $data = ['blocks' => new Collection([['type' => 'image', 'media' => 'medias://1'], ['type' => 'text', 'media' => 'x']])];

        $this->assertSame(['blocks.0.media'], PathPattern::matching([new PathPattern('blocks.*.media', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]])], $data));
    }

    /**
     * @return array<string, array{string, array<array-key, mixed>, string}>
     */
    public static function conditionsThatCantApply(): array
    {
        return [
            'after **' => ['body.**.media', [['at' => 'body.**', 'key' => 'type', 'in' => ['image']]], 'under `**`'],
            'after ** in a segment' => ['a.x**.b', [['at' => 'a.x**', 'key' => 'type', 'in' => ['image']]], 'under `**`'],
            'after ** at the end of a segment' => ['a.**x.b', [['at' => 'a.**x', 'key' => 'type', 'in' => ['image']]], 'under `**`'],
            'not a prefix' => ['blocks.*.media', [['at' => 'items.*', 'key' => 'type', 'in' => ['image']]], 'not at the first segments'],
            'longer than the path' => ['blocks.*', [['at' => 'blocks.*.media', 'key' => 'type', 'in' => ['image']]], 'not at the first segments'],
            'empty at' => ['blocks.*', [['at' => '', 'key' => 'type', 'in' => ['image']]], 'not at the first segments'],
            'no key' => ['blocks.*.media', [['at' => 'blocks.*', 'key' => '', 'in' => ['image']]], 'has no key'],
            'no values' => ['blocks.*.media', [['at' => 'blocks.*', 'key' => 'type', 'in' => []]], 'has no value'],
            'a value that is not a scalar' => ['blocks.*.media', [['at' => 'blocks.*', 'key' => 'type', 'in' => [['image']]]], 'not a string or an integer'],
            'not a condition' => ['blocks.*.media', ['blocks.*'], 'has an `at` pattern'],
            'a missing key' => ['blocks.*.media', [['at' => 'blocks.*', 'in' => ['image']]], 'has an `at` pattern'],
        ];
    }

    /**
     * #58: a condition that can't apply, such as one after `**`, is refused instead of
     * being ignored.
     *
     * @param  array<array-key, mixed>  $when
     */
    #[DataProvider('conditionsThatCantApply')]
    public function test_a_condition_that_cant_apply_is_refused(string $path, array $when, string $message)
    {
        $this->expectException(InvalidJsonData::class);
        $this->expectExceptionMessage($message);

        new PathPattern($path, $when);
    }

    public function test_a_condition_before_a_recursive_segment_applies()
    {
        $data = ['blocks' => [
            ['type' => 'text', 'body' => ['content' => [['attrs' => ['src' => 'medias://1']]]]],
            ['type' => 'quote', 'body' => ['content' => [['attrs' => ['src' => 'medias://2']]]]],
        ]];

        $this->assertSame(
            ['blocks.0.body.content', 'blocks.0.body.content.0', 'blocks.0.body.content.0.attrs', 'blocks.0.body.content.0.attrs.src'],
            PathPattern::matching([new PathPattern('blocks.*.body.**', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['text']]])], $data),
        );
    }
}
