<?php

namespace Folklore\JsonData\Tests\Feature;

use Folklore\JsonData\Exceptions\InvalidJsonData;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\Schema\Compiler;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\JsonData\Schema\UnionType;
use Folklore\JsonData\Tests\Feature\Fixtures\Offer;
use Folklore\JsonData\Tests\Feature\Fixtures\Prize;
use Folklore\JsonData\Tests\Feature\Fixtures\Wrapper;
use Illuminate\Support\Facades\Validator;

/**
 * Unions, objects whose schema is chosen by a discriminator (`Json::union()`): the typed
 * blocks of a page, nested down to a depth (docs/json-data.md, "Unions").
 */
class JsonDataUnionTest extends JsonDataTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('app.locale', 'fr');
        $app['config']->set('json-data.locales', ['fr', 'en']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        JsonData::map(['prize' => [Prize::class, 'handle']]);
        Offer::$schema = fn () => $this->schema();
    }

    protected function tearDown(): void
    {
        Offer::$schema = null;

        parent::tearDown();
    }

    /**
     * Typed blocks; a stack holds blocks, down to the depth.
     */
    private function blocks(int $depth = 2): UnionType
    {
        $variants = [
            'text' => Json::object(['body' => Json::string()->translatable()->required()])->additional(false),
            'image' => Json::object([
                'media' => Json::reference('medias')->relation('medias'),
                'caption' => Json::string(),
            ])->additional(false),
            'prize' => Json::object([
                'prize' => Json::reference('prize')->relation('prizes'),
                'quantity' => Json::integer()->default(1),
            ])->additional(false),
        ];
        if ($depth > 1) {
            $variants['stack'] = Json::object(['blocks' => Json::list($this->blocks($depth - 1))])->additional(false);
        }

        return Json::union('type', $variants);
    }

    private function schema(): ObjectType
    {
        return Json::object([
            'blocks' => Json::list($this->blocks()),
            'hero' => $this->blocks(1),
        ])->additional(false);
    }

    public function test_a_union_declares_the_references_of_each_variant_under_its_type()
    {
        $paths = array_map(
            fn (array $reference) => [$reference['path'], $reference['key'], $reference['when']],
            Compiler::compile($this->schema())['references'],
        );

        $this->assertSame([
            ['blocks.*.media', 'medias', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]]],
            ['blocks.*.prize', 'prize', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['prize']]]],
            ['blocks.*.blocks.*.media', 'medias', [
                ['at' => 'blocks.*', 'key' => 'type', 'in' => ['stack']],
                ['at' => 'blocks.*.blocks.*', 'key' => 'type', 'in' => ['image']],
            ]],
            ['blocks.*.blocks.*.prize', 'prize', [
                ['at' => 'blocks.*', 'key' => 'type', 'in' => ['stack']],
                ['at' => 'blocks.*.blocks.*', 'key' => 'type', 'in' => ['prize']],
            ]],
            ['hero.media', 'medias', [['at' => 'hero', 'key' => 'type', 'in' => ['image']]]],
            ['hero.prize', 'prize', [['at' => 'hero', 'key' => 'type', 'in' => ['prize']]]],
        ], $paths);
    }

    public function test_each_object_is_stored_as_its_variant()
    {
        $prize = Prize::create(['handle' => 'grand-prize']);
        $media = $this->makeMedia();

        $offer = new Offer(['handle' => 'offer']);
        JsonData::fill($offer, ['blocks' => [
            ['type' => 'text', 'body' => 'Bonjour'],
            ['type' => 'prize', 'prize' => $prize],
            ['type' => 'stack', 'blocks' => [['caption' => 'Logo', 'type' => 'image', 'media' => $media]]],
        ]]);
        $offer->save();

        $blocks = [
            ['type' => 'text', 'body' => ['fr' => 'Bonjour']],
            ['type' => 'prize', 'prize' => 'prize://grand-prize', 'quantity' => 1],
            ['type' => 'stack', 'blocks' => [['type' => 'image', 'caption' => 'Logo', 'media' => 'medias://'.$media->id]]],
        ];
        // The cast writes the discriminator first; MySQL and PostgreSQL store the keys in their own order
        $this->assertSame($blocks, json_decode($offer->getAttributes()['data'], true)['blocks']);
        $this->assertEquals($blocks, $this->rawData($offer)['blocks']);
        $this->assertSame([$prize->id], $offer->prizes()->pluck('prizes.id')->all());
        $this->assertSame([$media->id], $offer->medias()->pluck('medias.id')->all());

        $fresh = Offer::query()->findOrFail($offer->id);
        $this->assertTrue($fresh->data['blocks'][1]['prize']->is($prize));
        $this->assertTrue($fresh->data['blocks'][2]['blocks'][0]['media']->is($media));
    }

    public function test_an_object_keeps_its_stored_properties_only_for_the_same_type()
    {
        $offer = new Offer(['handle' => 'offer']);
        JsonData::fill($offer, ['hero' => ['type' => 'text', 'body' => 'Bonjour']]);
        $offer->save();

        JsonData::fill($offer, ['hero' => ['body' => ['en' => 'Hello']]]);
        $offer->save();
        $this->assertSame(['type' => 'text', 'body' => ['fr' => 'Bonjour', 'en' => 'Hello']], json_decode($offer->getAttributes()['data'], true)['hero']);
        $this->assertEquals(['type' => 'text', 'body' => ['fr' => 'Bonjour', 'en' => 'Hello']], $this->rawData($offer)['hero']);

        JsonData::fill($offer, ['hero' => ['type' => 'image', 'caption' => 'Logo']]);
        $offer->save();
        $this->assertEquals(['type' => 'image', 'caption' => 'Logo'], $this->rawData($offer)['hero']);
    }

    /**
     * #62: as fill() does, the rules check an object without a discriminator with the
     * variant of the stored object, for a union that isn't under a list or a map.
     */
    public function test_the_rules_check_a_partial_object_with_the_stored_variant()
    {
        $offer = new Offer(['handle' => 'offer']);
        JsonData::fill($offer, ['hero' => ['type' => 'text', 'body' => 'Bonjour']]);
        $offer->save();

        $input = ['hero' => ['body' => ['en' => 'Hello']]];
        $validator = Validator::make($input, Json::rules($offer, 'data'));
        $this->assertFalse($validator->fails(), $validator->errors()->toJson());
        $this->assertEquals($input, $validator->validated());
        JsonData::fill($offer, $validator->validated());
        $this->assertSame(['type' => 'text', 'body' => ['fr' => 'Bonjour', 'en' => 'Hello']], JsonData::stored($offer, 'data')['hero']);

        // Checked with the stored variant's rules: `text` has no caption, and a body is a string
        $errors = Validator::make(['hero' => ['body' => ['en' => 5], 'caption' => 'Logo']], Json::rules($offer, 'data'))->errors();
        $this->assertSame(['hero', 'hero.body.en'], collect($errors->keys())->sort()->values()->all());

        // A null discriminator is given, as fill() reads it
        $errors = Validator::make(['hero' => ['type' => null, 'body' => 'Hello']], Json::rules($offer, 'data'))->errors();
        $this->assertSame(['hero'], $errors->keys());
    }

    public function test_the_rules_need_the_discriminator_of_a_new_model_or_under_a_list()
    {
        $message = 'The hero.type must be one of: text, image, prize.';
        $errors = Validator::make(['hero' => ['body' => 'Hello']], Json::rules(new Offer, 'data'))->errors();
        $this->assertSame([$message], $errors->get('hero'));

        $offer = new Offer(['handle' => 'offer']);
        JsonData::fill($offer, ['blocks' => [['type' => 'text', 'body' => 'Bonjour']]]);
        $offer->save();
        $errors = Validator::make(['blocks' => [['body' => 'Hello']]], Json::rules($offer, 'data'))->errors();
        $this->assertSame(['blocks.0'], $errors->keys());

        // A stored model without a hero has no variant to fall back on
        $errors = Validator::make(['hero' => ['body' => 'Hello']], Json::rules($offer, 'data'))->errors();
        $this->assertSame([$message], $errors->get('hero'));
    }

    public function test_an_unknown_type_is_refused()
    {
        $this->expectException(InvalidJsonData::class);
        $this->expectExceptionMessage('[video] at [data.blocks.0.type] is not one of the variants of its union.');

        JsonData::fill(new Offer, ['blocks' => [['type' => 'video']]]);
    }

    public function test_a_key_outside_of_a_closed_variant_is_refused()
    {
        $this->expectException(InvalidJsonData::class);
        $this->expectExceptionMessage('[data.blocks.0.extra]');

        JsonData::fill(new Offer, ['blocks' => [['type' => 'text', 'body' => 'Bonjour', 'extra' => true]]]);
    }

    public function test_the_rules_check_each_object_with_the_rules_of_its_variant()
    {
        Prize::create(['handle' => 'grand-prize']);
        $input = [
            'blocks' => [
                ['type' => 'text'],
                ['type' => 'image', 'caption' => 5],
                ['type' => 'video'],
                ['type' => 'stack', 'blocks' => [['type' => 'prize', 'prize' => 'prize://unknown']]],
                ['type' => 'text', 'body' => 'Bonjour', 'extra' => true],
                'not an object',
            ],
            'hero' => ['type' => 'prize', 'quantity' => 'many'],
        ];

        $validator = Validator::make($input, Json::rules(new Offer, 'data'));

        $this->assertSame([
            'blocks.0.body',
            'blocks.1.caption',
            'blocks.2',
            'blocks.3.blocks.0.prize',
            'blocks.4',
            'blocks.5',
            'hero.quantity',
        ], collect($validator->errors()->keys())->sort()->values()->all());
    }

    public function test_valid_objects_pass_and_are_validated_whole()
    {
        Prize::create(['handle' => 'grand-prize']);
        $input = [
            'blocks' => [
                ['type' => 'text', 'body' => ['fr' => 'Bonjour', 'en' => 'Hello']],
                ['type' => 'stack', 'blocks' => [['type' => 'prize', 'prize' => 'prize://grand-prize']]],
            ],
            'hero' => ['type' => 'image', 'caption' => 'Logo'],
        ];

        $validator = Validator::make($input, Json::rules(new Offer, 'data'));

        $this->assertFalse($validator->fails(), $validator->errors()->toJson());
        $this->assertEquals($input, $validator->validated());
    }

    public function test_a_union_needs_variants_without_the_discriminator()
    {
        try {
            Json::union('type', []);
            $this->fail('A union without variants was accepted.');
        } catch (InvalidJsonData $exception) {
            $this->assertStringContainsString('has no variant', $exception->getMessage());
        }

        $this->expectException(InvalidJsonData::class);
        $this->expectExceptionMessage('declares the discriminator [type]');
        Json::union('type', ['text' => Json::object(['type' => Json::string()])]);
    }

    /**
     * #58: paths are plain, so a property name with `[`, `]`, `=` or `|` is a key like any
     * other, not a condition.
     */
    public function test_a_property_named_with_brackets_is_a_plain_key()
    {
        $media = $this->makeMedia();
        Offer::$schema = fn () => Json::object([
            'size[w=h]' => Json::reference('medias')->relation('medias'),
            'blocks' => Json::list(Json::union('type', [
                'image' => Json::object(['media|alt' => Json::reference('medias')->relation('medias')]),
            ])),
        ]);

        $this->assertSame(
            [['size[w=h]', null], ['blocks.*.media|alt', [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]]]],
            array_map(fn (array $reference) => [$reference['path'], $reference['when'] ?? null], Compiler::compile((new Offer)->jsonDataSchema('data') ?? Json::object([]))['references']),
        );

        $offer = new Offer(['handle' => 'offer']);
        JsonData::fill($offer, ['size[w=h]' => $media, 'blocks' => [['type' => 'image', 'media|alt' => $media]]]);
        $offer->save();

        // MySQL and PostgreSQL store the keys in their own order
        $this->assertEquals([
            'size[w=h]' => 'medias://'.$media->id,
            'blocks' => [['type' => 'image', 'media|alt' => 'medias://'.$media->id]],
        ], $this->rawData($offer));
        $fresh = Offer::query()->findOrFail($offer->id);
        $this->assertTrue($fresh->data['size[w=h]']->is($media));
        $this->assertTrue($fresh->data['blocks'][0]['media|alt']->is($media));
        $this->assertSame([$media->id], $fresh->medias()->pluck('medias.id')->all());
    }

    public function test_variants_that_share_a_property_declare_it_once()
    {
        $references = Compiler::compile(Json::object([
            'blocks' => Json::list(Json::union('type', [
                'image' => Json::object(['media' => Json::reference('medias')->relation('medias'), 'caption' => Json::string()]),
                'text' => Json::object(['body' => Json::string()]),
                'gallery' => Json::object(['media' => Json::reference('medias')->relation('medias')]),
            ])),
        ]))['references'];

        $this->assertSame([
            ['path' => 'blocks.*.media', 'key' => 'medias', 'relation' => 'medias', 'when' => [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image', 'gallery']]]],
        ], $references);
    }

    public function test_variants_may_declare_a_shared_path_differently()
    {
        $references = Compiler::compile(Json::object([
            'hero' => Json::union('type', [
                'won' => Json::object(['prize' => Json::reference('prize')->relation('prizes')]),
                'offered' => Json::object(['prize' => Json::reference('prize')]),
            ]),
        ]))['references'];

        $this->assertSame([
            ['path' => 'hero.prize', 'key' => 'prize', 'relation' => 'prizes', 'when' => [['at' => 'hero', 'key' => 'type', 'in' => ['won']]]],
            ['path' => 'hero.prize', 'key' => 'prize', 'when' => [['at' => 'hero', 'key' => 'type', 'in' => ['offered']]]],
        ], $references);
    }

    /**
     * #50: the path of a variant (`card`'s translatable `video`, `blocks.*.video.*` when `blocks.*` is a `card`)
     * doesn't capture the value of another variant at the same key (`video`'s `video.embed`).
     */
    public function test_a_variant_path_only_applies_to_the_objects_of_its_type()
    {
        Offer::$schema = fn () => Json::object([
            'blocks' => Json::list(Json::union('type', [
                'card' => Json::object([
                    'video' => Json::reference('medias')->relation('medias')->nullable()->translatable(),
                ]),
                'video' => Json::object([
                    'video' => Json::object([
                        'media' => Json::reference('medias')->relation('medias')->nullable(),
                        'embed' => Json::any(),
                    ]),
                ]),
            ])),
        ]);
        $media = $this->makeMedia();
        $other = $this->makeMedia();
        $embed = ['provider' => 'youtube', 'id' => (string) $other->id, 'url' => 'https://youtu.be/123456'];

        $offer = new Offer(['handle' => 'offer']);
        JsonData::fill($offer, ['blocks' => [
            ['type' => 'video', 'video' => ['media' => $media, 'embed' => $embed]],
            ['type' => 'card', 'video' => ['fr' => $other]],
        ]]);
        $offer->save();

        $this->assertEquals([
            ['type' => 'video', 'video' => ['media' => 'medias://'.$media->id, 'embed' => $embed]],
            ['type' => 'card', 'video' => ['fr' => 'medias://'.$other->id]],
        ], $this->rawData($offer)['blocks']);

        $fresh = Offer::query()->findOrFail($offer->id);
        // MySQL and PostgreSQL store the keys in their own order
        $this->assertEquals($embed, $fresh->data['blocks'][0]['video']['embed']);
        $this->assertTrue($fresh->data['blocks'][0]['video']['media']->is($media));
        $this->assertTrue($fresh->data['blocks'][1]['video']['fr']->is($other));
        $this->assertEqualsCanonicalizing([$media->id, $other->id], $fresh->medias()->pluck('medias.id')->all());

        // A raw write of the same data, without fill(), is read the same way
        $offer->data = ['blocks' => [['type' => 'video', 'video' => ['embed' => $embed]]]];
        $offer->save();
        $this->assertEquals([['type' => 'video', 'video' => ['embed' => $embed]]], $this->rawData($offer)['blocks']);
        $this->assertSame([], $offer->medias()->pluck('medias.id')->all());
    }

    /**
     * #60: a model given by raw assignment in an object without a discriminator, or with an
     * unknown one, is at no declared path. It is refused instead of being stored whole.
     */
    public function test_a_model_in_an_object_without_a_known_type_is_refused()
    {
        $media = $this->makeMedia();

        foreach ([[], ['type' => 'Image'], ['type' => 'text']] as $type) {
            $offer = new Offer(['handle' => 'offer']);
            try {
                $offer->data = ['blocks' => [[...$type, 'media' => $media]]];
                $this->fail('A model at no declared path was accepted: '.json_encode($type));
            } catch (InvalidJsonData $exception) {
                $this->assertStringContainsString('[blocks.0.media]', $exception->getMessage());
            }
            $this->assertFalse($offer->exists);
        }
    }

    /**
     * #60: a value that the unwrappers turn into a model, such as an entity, is refused at
     * no declared path too; one at a declared path is prepared.
     */
    public function test_an_unwrappable_value_at_no_declared_path_is_refused()
    {
        JsonData::unwrapUsing(fn (object $value) => $value instanceof Wrapper ? $value->model : $value);
        $media = $this->makeMedia();

        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['blocks' => [['type' => 'image', 'media' => new Wrapper($media)]]];
        $offer->save();
        $this->assertSame('medias://'.$media->id, $this->rawData($offer)['blocks'][0]['media']);

        $this->expectException(InvalidJsonData::class);
        $this->expectExceptionMessage('[hero.media]');
        $offer->data = ['hero' => ['media' => new Wrapper($media)]];
    }

    /**
     * #60: a model at a path that declares no reference, such as an `any()` node, is
     * refused too, also in a collection.
     */
    public function test_a_model_at_an_undeclared_path_is_refused()
    {
        Offer::$schema = null;
        $media = $this->makeMedia();

        foreach ([['extra' => $media], ['extra' => ['nested' => collect([$media])]]] as $data) {
            try {
                $offer = new Offer(['handle' => 'offer']);
                $offer->data = $data;
                $this->fail('A model at an undeclared path was accepted.');
            } catch (InvalidJsonData $exception) {
                $this->assertStringContainsString('[extra', $exception->getMessage());
            }
        }

        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['extra' => ['name' => 'folklore'], 'gallery' => [$media]];
        $offer->save();
        $this->assertSame(['medias://'.$media->id], $this->rawData($offer)['gallery']);
    }

    public function test_a_node_under_a_union_has_no_input_key_or_column()
    {
        $this->expectException(InvalidJsonData::class);
        $this->expectExceptionMessage('under a list, a map or a union');

        Compiler::compile(Json::object([
            'hero' => Json::union('type', ['text' => Json::object(['body' => Json::string()->extract('hero_body')])]),
        ]));
    }
}
