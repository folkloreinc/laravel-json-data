<?php

namespace Folklore\JsonData\Tests\Feature;

use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\JsonData\Schema\UnionType;
use Folklore\JsonData\Support\Paths;
use Folklore\JsonData\Tests\Feature\Fixtures\CountedBlock;
use Folklore\JsonData\Tests\Feature\Fixtures\Game;
use Folklore\JsonData\Tests\Feature\Fixtures\Media;
use Folklore\JsonData\Tests\Feature\Fixtures\Offer;
use Folklore\JsonData\Tests\Feature\Fixtures\Prize;

/**
 * #64: each call site walks a value once for its paths, whatever the number of patterns
 * its declarations have, and a value that is assigned isn't walked into its models.
 */
class JsonDataWalksTest extends JsonDataTestCase
{
    private const ROWS = 10;

    protected function setUp(): void
    {
        parent::setUp();

        JsonData::map(['prize' => [Prize::class, 'handle']]);
        Offer::$schema = fn () => $this->schema();
        CountedBlock::$arrays = 0;
    }

    protected function tearDown(): void
    {
        Offer::$schema = null;

        parent::tearDown();
    }

    /**
     * Blocks rich in unions: each level of stacks adds a union of five variants, and the
     * schema has some thirty reference patterns.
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
     * @return array<string, mixed>
     */
    private function document(Media $media, Prize $prize): array
    {
        $blocks = [];
        for ($index = 0; $index < 20; $index++) {
            $blocks[] = ['type' => 'image', 'media' => $media, 'caption' => "Image {$index}"];
            $blocks[] = ['type' => 'stack', 'blocks' => [
                ['type' => 'prize', 'prize' => $prize],
                ['type' => 'gallery', 'media' => [$media, $media]],
                ['type' => 'text', 'body' => ['fr' => 'Texte']],
            ]];
        }

        return ['blocks' => $blocks, 'hero' => ['type' => 'image', 'media' => $media]];
    }

    /**
     * The walks of a callback, and its result.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return array{int, T}
     */
    private function walks(callable $callback): array
    {
        $before = Paths::walks();
        $result = $callback();

        return [Paths::walks() - $before, $result];
    }

    public function test_assigning_a_value_walks_it_once()
    {
        $offer = new Offer(['handle' => 'offer']);
        $value = $this->document($this->makeMedia(), Prize::create(['handle' => 'grand-prize']));

        [$walks] = $this->walks(fn () => $offer->data = $value);

        $this->assertSame(1, $walks);
    }

    public function test_listing_loading_and_syncing_walk_each_value_once()
    {
        $media = $this->makeMedia();
        $prize = Prize::create(['handle' => 'grand-prize']);
        for ($row = 0; $row < self::ROWS; $row++) {
            $offer = new Offer(['handle' => "offer-{$row}"]);
            $offer->data = $this->document($media, $prize);
            $offer->save();
        }
        $offers = Offer::query()->get();

        // One walk per row, to list its references, whatever the number of patterns
        [$walks] = $this->walks(fn () => JsonData::load($offers));
        $this->assertSame(self::ROWS, $walks);

        [$walks, $references] = $this->walks(fn () => JsonData::references($offers[0]));
        $this->assertSame(1, $walks);
        $this->assertCount(20 * 4 + 1, $references);

        [$walks, $plan] = $this->walks(fn () => JsonDataCast::syncRelations($offers[0], null, true));
        $this->assertSame(1, $walks);
        $this->assertSame([$media->id], $plan['medias']['ids'] ?? null);
    }

    /**
     * #64: a model in an assigned value is prepared at its path, without its attributes,
     * which may read JSON casts of their own, being read as an array once per pattern.
     */
    public function test_assigning_a_value_doesnt_read_the_models_in_it_as_arrays()
    {
        $blocks = [];
        for ($index = 0; $index < self::ROWS; $index++) {
            $blocks[] = CountedBlock::create(['type' => 'text']);
        }
        $media = $this->makeMedia();
        $game = new Game(['handle' => 'game']);

        $game->data = ['blocks' => $blocks, 'image' => ['fr' => $media], 'questions' => [['choices' => [['image' => $media]]]]];
        $game->save();

        $this->assertSame(0, CountedBlock::$arrays);
        $this->assertSame(
            array_map(fn (CountedBlock $block) => 'blocks://'.$block->id, $blocks),
            json_decode((string) $game->getAttributes()['data'], true)['blocks'],
        );
    }

    /**
     * Collections in an assigned value are walked as their items, the models in them
     * prepared without being read as arrays either.
     */
    public function test_a_collection_of_models_is_walked_as_its_items()
    {
        $blocks = CountedBlock::query()->whereKey([CountedBlock::create(['type' => 'text'])->id, CountedBlock::create(['type' => 'text'])->id])->get();
        $references = $blocks->map(fn (CountedBlock $block) => 'blocks://'.$block->id)->all();
        CountedBlock::$arrays = 0;
        $game = new Game(['handle' => 'game']);

        $game->data = ['blocks' => $blocks];
        $game->save();

        $this->assertSame(0, CountedBlock::$arrays);
        $this->assertSame(
            $references,
            json_decode((string) $game->getAttributes()['data'], true)['blocks'],
        );
    }
}
