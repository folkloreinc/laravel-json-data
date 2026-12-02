<?php

namespace Folklore\JsonData\Tests\Feature;

use Folklore\JsonData\JsonData;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\JsonData\Schema\Schemas;
use Folklore\JsonData\Schema\UnionType;
use Folklore\JsonData\Tests\Feature\Fixtures\CachedOffer;
use Folklore\JsonData\Tests\Feature\Fixtures\Offer;
use Folklore\JsonData\Tests\Feature\Fixtures\Prize;

/**
 * #63: a model that gives a key for its schema (`CachesJsonDataSchema`) shares it with the
 * models of its class that give the same key, so that a batch of rows builds and compiles
 * it once, instead of once per row.
 */
class JsonDataSchemaCacheTest extends JsonDataTestCase
{
    private const ROWS = 20;

    protected function setUp(): void
    {
        parent::setUp();

        JsonData::map(['prize' => [Prize::class, 'handle']]);
        Offer::$schema = fn () => $this->schema();
        CachedOffer::$builds = [];
    }

    protected function tearDown(): void
    {
        Offer::$schema = null;

        parent::tearDown();
    }

    /**
     * Blocks rich in unions: each level of stacks adds a union of five variants.
     */
    private function blocks(int $depth): UnionType
    {
        $variants = [
            'text' => Json::object(['body' => Json::string()->translatable()]),
            'image' => Json::object(['media' => Json::reference('medias')->relation('medias'), 'caption' => Json::string()]),
            'gallery' => Json::object(['media' => Json::list(Json::reference('medias')->relation('medias'))]),
            'prize' => Json::object(['prize' => Json::reference('prize')->relation('prizes')]),
        ];
        if ($depth > 1) {
            $variants['stack'] = Json::object(['blocks' => Json::list($this->blocks($depth - 1))]);
        }

        return Json::union('type', $variants);
    }

    private function schema(): ObjectType
    {
        return Json::object(['blocks' => Json::list($this->blocks(4)), 'hero' => $this->blocks(2)]);
    }

    /**
     * @param  class-string<Offer>  $class
     */
    private function seedOffers(string $class, string $prefix): void
    {
        $media = $this->makeMedia();
        $prize = Prize::create(['handle' => 'prize-'.$prefix]);
        for ($row = 0; $row < self::ROWS; $row++) {
            $offer = new $class(['handle' => "{$prefix}-{$row}"]);
            $offer->data = ['blocks' => [
                ['type' => 'image', 'media' => $media],
                ['type' => 'stack', 'blocks' => [['type' => 'prize', 'prize' => $prize], ['type' => 'gallery', 'media' => [$media]]]],
            ], 'hero' => ['type' => 'image', 'media' => $media]];
            $offer->save();
        }
        // As a later request would, which hasn't built the schemas yet
        JsonData::registry()->schemas = [];
        CachedOffer::$builds = [];
    }

    /**
     * @param  class-string<Offer>  $class
     * @return array{builds: int, schemas: int}
     */
    private function loadAndRead(string $class): array
    {
        $offers = $class::query()->orderBy('id')->get();
        JsonData::load($offers);
        $schemas = [];
        foreach ($offers as $offer) {
            $this->assertTrue($offer->data['blocks'][1]['blocks'][0]['prize'] instanceof Prize);
            JsonData::references($offer);
            $schemas[spl_object_id(JsonData::schema($offer, 'data'))] = true;
        }

        return [
            'builds' => $class === CachedOffer::class
                ? CachedOffer::$builds['data'] ?? 0
                : array_sum(array_map(fn (Offer $offer) => $offer->schemaCalls['data'] ?? 0, $offers->all())),
            'schemas' => count($schemas),
        ];
    }

    public function test_rows_that_give_the_same_key_build_and_compile_their_schema_once()
    {
        $this->seedOffers(CachedOffer::class, 'a');

        // Every row has its own schema, each compiled, without a key
        $this->assertSame(['builds' => self::ROWS, 'schemas' => self::ROWS], $this->loadAndRead(Offer::class));
        // With one, the rows share one schema: built once, and compiled once with it
        $this->assertSame(['builds' => 1, 'schemas' => 1], $this->loadAndRead(CachedOffer::class));
    }

    public function test_rows_that_give_another_key_build_their_own_schema()
    {
        $this->seedOffers(CachedOffer::class, 'a');
        $this->seedOffers(CachedOffer::class, 'b');

        $this->assertSame(['builds' => 2, 'schemas' => 2], $this->loadAndRead(CachedOffer::class));
    }

    public function test_a_new_application_builds_the_schema_again()
    {
        $offer = new CachedOffer(['handle' => 'a-1']);
        $schema = JsonData::schema($offer, 'data');
        $this->assertSame($schema, JsonData::schema(new CachedOffer(['handle' => 'a-2']), 'data'));

        $this->refreshApplication();

        $this->assertNotSame($schema, JsonData::schema(new CachedOffer(['handle' => 'a-2']), 'data'));
        $this->assertSame(2, CachedOffer::$builds['data']);
    }

    public function test_a_model_without_a_key_builds_its_own()
    {
        $this->assertNotSame(JsonData::schema(new CachedOffer, 'data'), JsonData::schema(new CachedOffer, 'data'));
        $this->assertSame(2, CachedOffer::$builds['data']);
    }

    /**
     * A compiled schema holds the locales it was built with (the columns of translatable
     * nodes), and a worker keeps the registry from one request to the next: the locales
     * are part of the key.
     */
    public function test_other_locales_build_their_own_schema()
    {
        config(['json-data.locales' => ['fr', 'en']]);
        $schema = JsonData::schema(new CachedOffer(['handle' => 'a-1']), 'data');

        config(['json-data.locales' => ['de']]);
        $this->assertNotSame($schema, JsonData::schema(new CachedOffer(['handle' => 'a-2']), 'data'));

        config(['json-data.locales' => ['fr', 'en']]);
        $this->assertSame($schema, JsonData::schema(new CachedOffer(['handle' => 'a-3']), 'data'));
        $this->assertSame(2, CachedOffer::$builds['data']);
    }

    public function test_the_shared_schemas_are_bounded()
    {
        Offer::$schema = fn () => Json::object(['title' => Json::string()]);
        $first = JsonData::schema(new CachedOffer(['handle' => 'k0-1']), 'data');
        for ($key = 1; $key <= Schemas::SHARED; $key++) {
            JsonData::schema(new CachedOffer(['handle' => "k{$key}-1"]), 'data');
        }

        $this->assertCount(Schemas::SHARED, JsonData::registry()->schemas);
        // The first one was dropped, the last ones are still shared
        $this->assertNotSame($first, JsonData::schema(new CachedOffer(['handle' => 'k0-2']), 'data'));
        $last = JsonData::schema(new CachedOffer(['handle' => 'k'.Schemas::SHARED.'-1']), 'data');
        $this->assertSame($last, JsonData::schema(new CachedOffer(['handle' => 'k'.Schemas::SHARED.'-2']), 'data'));
    }
}
