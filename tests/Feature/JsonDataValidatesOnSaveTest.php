<?php

namespace Folklore\JsonData\Tests\Feature;

use Folklore\JsonData\Exceptions\InvalidJsonData;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\Compiler;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\JsonData\Tests\Feature\Fixtures\Offer;
use Folklore\JsonData\Tests\Feature\Fixtures\Prize;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `validatesOnSave()`: the stored value of a JSON attribute is validated against its schema
 * when the model is saved (docs/json-data.md, "Validating on save", decisions/0023, #16).
 */
class JsonDataValidatesOnSaveTest extends JsonDataTestCase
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

    private function schema(): ObjectType
    {
        return Json::object([
            'title' => Json::string()->translatable()->required()->max(20),
            'tagline' => Json::string()->input('subtitle'),
            'quantity' => Json::integer()->min(1)->default(1),
            'prize' => Json::reference('prize')->relation('prizes'),
            'image' => Json::reference('medias')->relation('medias'),
            'seo' => Json::object(['title' => Json::string()->required(), 'description' => Json::string()]),
            'blocks' => Json::list(Json::union('type', [
                'text' => Json::object(['body' => Json::string()->required()])->additional(false),
                'prize' => Json::object(['prize' => Json::reference('prize')->relation('prizes')]),
            ])),
        ])->additional(false)->validatesOnSave();
    }

    /**
     * @return array<string, list<string>>
     */
    private function errorsOfSaving(Offer $offer): array
    {
        try {
            $offer->save();
        } catch (ValidationException $exception) {
            return $exception->errors();
        }
        $this->fail('The save was not refused.');
    }

    public function test_a_valid_value_is_saved()
    {
        $prize = Prize::create(['handle' => 'grand-prize']);

        $offer = new Offer(['handle' => 'offer']);
        JsonData::fill($offer, [
            'title' => 'Bonjour',
            'subtitle' => 'Salut',
            'prize' => $prize,
            'blocks' => [['type' => 'text', 'body' => 'Texte'], ['type' => 'prize', 'prize' => 'grand-prize']],
        ]);
        $offer->save();

        $this->assertTrue($offer->exists);
        $this->assertSame([$prize->id], $offer->prizes()->pluck('prizes.id')->all());
    }

    public function test_a_raw_write_that_the_schema_refuses_isnt_saved()
    {
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = [
            'title' => 'Bonjour',
            'quantity' => 0,
            'seo' => ['description' => 'Description'],
            'unknown' => true,
        ];

        $errors = $this->errorsOfSaving($offer);

        $this->assertFalse($offer->exists);
        $this->assertSame(0, DB::table('offers')->count());
        // Keyed by the attribute and the stored path
        $this->assertSame(['data', 'data.title', 'data.quantity', 'data.seo.title'], array_keys($errors));
    }

    public function test_required_is_required_on_a_stored_model_and_with_a_default()
    {
        Offer::$schema = fn () => Json::object([
            'title' => Json::string()->required(),
            'quantity' => Json::integer()->required()->default(1),
        ])->validatesOnSave();

        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['title' => 'Bonjour', 'quantity' => 2];
        $offer->save();

        $offer->data = ['title' => 'Bonjour'];
        $this->assertSame(['data.quantity'], array_keys($this->errorsOfSaving($offer)));

        // fill() writes the default
        $offer = new Offer(['handle' => 'other']);
        JsonData::fill($offer, ['title' => 'Bonjour']);
        $offer->save();
        $this->assertSame(1, $offer->data['quantity']);
    }

    public function test_a_new_model_without_the_attribute_is_checked()
    {
        $offer = new Offer(['handle' => 'offer']);

        $this->assertSame(['data.title'], array_keys($this->errorsOfSaving($offer)));
    }

    public function test_a_translatable_value_is_stored_keyed_by_locales()
    {
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['title' => 'Bonjour'];
        $this->assertSame(['data.title'], array_keys($this->errorsOfSaving($offer)));

        $offer->data = ['title' => ['fr' => 'Bonjour', 'de' => 'Hallo']];
        $this->assertSame(['data.title'], array_keys($this->errorsOfSaving($offer)));

        $offer->data = ['title' => ['fr' => str_repeat('a', 21)]];
        $this->assertSame(['data.title.fr'], array_keys($this->errorsOfSaving($offer)));

        $offer->data = ['title' => ['fr' => 'Bonjour', 'en' => 'Hello']];
        $offer->save();
        $this->assertTrue($offer->exists);
    }

    public function test_the_variants_of_a_union_are_checked_at_their_paths()
    {
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = [
            'title' => ['fr' => 'Bonjour'],
            'blocks' => [['type' => 'text', 'body' => 'Texte'], ['type' => 'text'], ['type' => 'video']],
        ];

        $errors = $this->errorsOfSaving($offer);

        $this->assertArrayHasKey('data.blocks.1.body', $errors);
        $this->assertArrayHasKey('data.blocks.2', $errors);
        $this->assertArrayNotHasKey('data.blocks.0', $errors);
    }

    /**
     * With the per-variant paths of #50: a variant's reference doesn't check the value of
     * another variant at the same key, on save as when the references are written.
     */
    public function test_a_variant_reference_doesnt_check_another_variant_at_the_same_key()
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
        ])->validatesOnSave();
        $media = $this->makeMedia();
        $embed = ['provider' => 'youtube', 'id' => '123456', 'url' => 'https://youtu.be/123456'];

        $offer = new Offer(['handle' => 'offer']);
        JsonData::fill($offer, ['blocks' => [
            ['type' => 'video', 'video' => ['media' => $media, 'embed' => $embed]],
            ['type' => 'card', 'video' => ['fr' => $media]],
        ]]);
        $offer->save();
        $this->assertEquals($embed, $this->rawData($offer)['blocks'][0]['video']['embed']);

        // The card's video is a translatable reference, keyed by locales; its URL parses as a
        // reference of another key
        $offer->data = ['blocks' => [['type' => 'card', 'video' => $embed]]];
        $this->assertSame(['data.blocks.0.video', 'data.blocks.0.video.url'], array_keys($this->errorsOfSaving($offer)));
    }

    public function test_references_are_checked_for_their_form_without_resolving_them()
    {
        $offer = new Offer(['handle' => 'offer']);
        // A reference of another key isn't one of the node's
        DB::table('offers')->insert(['handle' => 'offer', 'data' => json_encode([
            'title' => ['fr' => 'Bonjour'],
            'prize' => 'medias://1',
        ])]);
        $offer = Offer::query()->firstOrFail();
        $offer->data = array_merge(JsonData::stored($offer, 'data') ?? [], ['tagline' => 'Salut']);
        $this->assertSame(['data.prize'], array_keys($this->errorsOfSaving($offer)));

        // A reference to a row deleted since doesn't refuse the save: it isn't resolved
        DB::table('offers')->where('id', $offer->id)->update(['data' => json_encode([
            'title' => ['fr' => 'Bonjour'],
            'prize' => 'prize://gone',
        ])]);
        $offer = Offer::query()->firstOrFail();
        $offer->data = array_merge(JsonData::stored($offer, 'data') ?? [], ['tagline' => 'Salut']);
        $offer->save();
        $this->assertSame('prize://gone', $this->rawData($offer)['prize'] ?? null);
        $this->assertSame('Salut', $this->rawData($offer)['tagline'] ?? null);
    }

    public function test_a_refused_save_doesnt_prepare_its_pending_values()
    {
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['prize' => 'grand-prize', 'quantity' => 0, 'title' => ['fr' => 'Bonjour']];

        // The prize doesn't exist yet: preparing the value would drop it
        $this->assertSame(['data.quantity'], array_keys($this->errorsOfSaving($offer)));
        $this->assertNull(JsonData::stored($offer, 'data')['prize'] ?? null);

        $prize = Prize::create(['handle' => 'grand-prize']);
        $offer->data = array_merge(JsonDataCast::storedWithPending($offer, 'data') ?? [], ['quantity' => 2]);
        $offer->save();

        $this->assertSame('prize://grand-prize', $this->rawData($offer)['prize'] ?? null);
        $this->assertSame([$prize->id], $offer->prizes()->pluck('prizes.id')->all());
    }

    /**
     * #61: a list, an object that its handler can't prepare, or a boolean at a reference
     * path is refused, instead of being stored as is or as null.
     */
    public function test_a_value_that_isnt_a_reference_is_refused_at_a_reference_path()
    {
        Prize::create(['handle' => 'grand-prize']);

        foreach ([[1, 2], ['name' => 'grand-prize'], true, false] as $value) {
            $offer = new Offer(['handle' => 'offer']);
            $offer->data = ['title' => ['fr' => 'Bonjour'], 'prize' => $value];
            $this->assertSame(['data.prize'], array_keys($this->errorsOfSaving($offer)), json_encode($value));
            $this->assertFalse($offer->exists);
        }

        // An object with the `id` of a prize is one that its handler prepares
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['title' => ['fr' => 'Bonjour'], 'prize' => ['id' => 'grand-prize']];
        $offer->save();
        $this->assertSame('prize://grand-prize', $this->rawData($offer)['prize'] ?? null);
    }

    /**
     * #61: a pending value that its handler can't prepare refuses the save at its path,
     * instead of being written as null; it stays pending, and is prepared once it can be.
     */
    public function test_a_value_that_cant_be_prepared_refuses_the_save()
    {
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = [
            'title' => ['fr' => 'Bonjour'],
            'prize' => 'does-not-exist',
            'blocks' => [['type' => 'prize', 'prize' => 'grand-prize']],
        ];

        $this->assertSame(['data.prize', 'data.blocks.0.prize'], array_keys($this->errorsOfSaving($offer)));
        $this->assertFalse($offer->exists);
        $this->assertSame(0, Offer::query()->count());

        $prize = Prize::create(['handle' => 'grand-prize']);
        $offer->data = array_merge(JsonDataCast::storedWithPending($offer, 'data') ?? [], ['prize' => 'grand-prize']);
        $offer->save();

        $this->assertSame('prize://grand-prize', $this->rawData($offer)['prize'] ?? null);
        $this->assertSame('prize://grand-prize', $this->rawData($offer)['blocks'][0]['prize'] ?? null);
        $this->assertSame([$prize->id], $offer->prizes()->pluck('prizes.id')->all());
    }

    public function test_an_attribute_that_the_save_doesnt_change_isnt_checked_again()
    {
        DB::table('offers')->insert(['handle' => 'offer', 'data' => json_encode(['quantity' => 0])]);
        $offer = Offer::query()->firstOrFail();

        $offer->handle = 'renamed';
        $offer->save();

        $this->assertSame('renamed', $offer->fresh()?->handle);
    }

    public function test_a_schema_without_the_option_isnt_checked()
    {
        Offer::$schema = fn () => Json::object(['title' => Json::string()->required()]);

        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['title' => 12];
        $offer->save();

        $this->assertTrue($offer->exists);
    }

    public function test_a_save_without_events_isnt_checked()
    {
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['quantity' => 0];
        $offer->saveQuietly();

        $this->assertTrue($offer->exists);
    }

    public function test_the_option_is_only_on_the_root()
    {
        $this->expectException(InvalidJsonData::class);
        $this->expectExceptionMessage('validatesOnSave() is an option of the root of a schema: [seo]');

        Compiler::compile(Json::object(['seo' => Json::object([])->validatesOnSave()]));
    }
}
