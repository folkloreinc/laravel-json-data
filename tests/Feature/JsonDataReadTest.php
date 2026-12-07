<?php

namespace Folklore\JsonData\Tests\Feature;

use Folklore\JsonData\JsonData;
use Folklore\JsonData\Tests\Feature\Fixtures\Block;
use Folklore\JsonData\Tests\Feature\Fixtures\Game;
use Folklore\JsonData\Tests\Feature\Fixtures\Media;
use Illuminate\Support\Facades\DB;

/**
 * The value that `get()` resolved is read again while the raw attribute, the model's
 * attributes and its loaded relations are the same (#86, docs/json-data.md, "Memoization").
 */
class JsonDataReadTest extends JsonDataTestCase
{
    /**
     * How often the declared `image.*` paths were read: once per resolution of the value.
     */
    private int $resolutions = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Game::$imageOptions = [
            'skip' => function (mixed $item, string $path, string $operation) {
                if ($operation === 'get') {
                    $this->resolutions++;
                }

                return false;
            },
        ];
    }

    /**
     * A game read from the database, with an image, a block and the given data.
     *
     * @param  array<string, mixed>  $data
     */
    private function storedGame(Media $media, Block $block, array $data = []): Game
    {
        $game = Game::create(['handle' => 'quiz']);
        DB::table('games')->where('id', $game->id)->update([
            'data' => json_encode(array_merge([
                'image' => ['fr' => 'medias://'.$media->id],
                'blocks' => ['blocks://'.$block->id],
            ], $data)),
        ]);
        // A block resolves through the game's relation, as in 1.x
        $game->blocks()->attach($block);

        return Game::findOrFail($game->id);
    }

    public function test_a_second_read_does_not_resolve_the_value_again()
    {
        $media = $this->makeMedia();
        $block = $this->makeBlock();
        $game = $this->storedGame($media, $block);

        $first = $game->data;
        $this->assertSame(1, $this->resolutions);

        DB::enableQueryLog();
        $second = $game->data;

        $this->assertSame(1, $this->resolutions);
        $this->assertSame([], DB::getQueryLog());
        $this->assertSame($first, $second);
        $this->assertTrue($second['image']['fr']->is($media));
        $this->assertTrue($second['blocks'][0]->is($block));
    }

    public function test_changing_the_read_value_does_not_change_the_next_read()
    {
        $game = $this->storedGame($this->makeMedia(), $this->makeBlock(), ['title' => ['fr' => 'Quiz']]);

        $data = $game->data;
        $data['title']['fr'] = 'Changed';

        $this->assertSame('Quiz', $game->data['title']['fr']);
    }

    public function test_assigning_the_attribute_resolves_it_again()
    {
        $media = $this->makeMedia();
        $game = $this->storedGame($media, $this->makeBlock(), ['title' => ['fr' => 'Quiz']]);
        $game->data;

        $game->data = array_merge(JsonData::stored($game, 'data'), ['title' => ['fr' => 'Trivia']]);

        $this->assertSame('Trivia', $game->data['title']['fr']);
        $this->assertTrue($game->data['image']['fr']->is($media));
        $this->assertSame(2, $this->resolutions);
    }

    public function test_a_value_assigned_and_not_saved_yet_reads_as_assigned()
    {
        $game = $this->storedGame($this->makeMedia(), $this->makeBlock());
        $game->data;
        $other = Media::create(['name' => 'other']);

        $game->data = array_merge(JsonData::stored($game, 'data'), ['image' => ['fr' => $other]]);

        $this->assertSame($other, $game->data['image']['fr']);
        $this->assertSame($other, $game->data['image']['fr']);

        $game->save();

        $this->assertTrue($game->data['image']['fr']->is($other));
        $this->assertSame('medias://'.$other->id, JsonData::stored($game, 'data')['image']['fr']);
    }

    public function test_saving_resolves_it_again()
    {
        $game = $this->storedGame($this->makeMedia(), $this->makeBlock());
        $game->data;

        $game->handle = 'trivia';
        $game->save();
        $game->data;

        $this->assertSame(2, $this->resolutions);
    }

    public function test_loading_the_references_resolves_it_again()
    {
        $media = $this->makeMedia();
        $game = $this->storedGame($media, $this->makeBlock());
        $game->data;

        // Another instance of the media, as a load from another request would give
        $media->update(['name' => 'renamed']);
        JsonData::load([$game]);

        $this->assertSame('renamed', $game->data['image']['fr']->name);
        $this->assertSame(2, $this->resolutions);
    }

    public function test_refreshing_the_model_reads_the_value_of_the_row()
    {
        $media = $this->makeMedia();
        $game = $this->storedGame($media, $this->makeBlock(), ['title' => ['fr' => 'Quiz']]);
        $game->data;

        DB::table('games')->where('id', $game->id)->update([
            'data' => json_encode(['title' => ['fr' => 'Trivia'], 'image' => ['fr' => 'medias://'.$media->id]]),
        ]);
        $game->refresh();

        $this->assertSame('Trivia', $game->data['title']['fr']);
        $this->assertTrue($game->data['image']['fr']->is($media));
    }

    public function test_changing_a_loaded_relation_resolves_it_again()
    {
        $block = $this->makeBlock();
        $game = $this->storedGame($this->makeMedia(), $block);
        $this->assertTrue($game->data['blocks'][0]->is($block));

        // A block through the relation of an unmapped key, as in 1.x
        $game->setRelation('blocks', $game->newCollection());

        $this->assertNull($game->data['blocks'][0]);
        $this->assertSame(2, $this->resolutions);
    }

    public function test_another_attribute_resolves_it_again()
    {
        $game = $this->storedGame($this->makeMedia(), $this->makeBlock());
        $game->data;

        $game->handle = 'trivia';
        $game->data;

        $this->assertSame(2, $this->resolutions);
    }

    public function test_the_value_is_kept_per_model()
    {
        $media = $this->makeMedia();
        $block = $this->makeBlock();
        $game = $this->storedGame($media, $block);
        $other = $this->storedGame($this->makeMedia(), $block);
        $same = Game::findOrFail($game->id);

        $this->assertTrue($game->data['image']['fr']->is($media));
        $this->assertFalse($other->data['image']['fr']->is($media));
        $this->assertTrue($same->data['image']['fr']->is($media));
        $this->assertSame(3, $this->resolutions);
    }

    public function test_a_clone_resolves_its_own_value()
    {
        $media = $this->makeMedia();
        $game = $this->storedGame($media, $this->makeBlock(), ['title' => ['fr' => 'Quiz']]);
        $game->data;

        $clone = clone $game;
        $clone->data;
        $this->assertSame(2, $this->resolutions);

        $clone->data = array_merge(JsonData::stored($clone, 'data'), ['title' => ['fr' => 'Trivia']]);

        $this->assertSame('Trivia', $clone->data['title']['fr']);
        $this->assertSame('Quiz', $game->data['title']['fr']);
    }

    public function test_the_original_value_reads_as_original()
    {
        $game = $this->storedGame($this->makeMedia(), $this->makeBlock(), ['title' => ['fr' => 'Quiz']]);
        $game->data;

        $game->data = array_merge(JsonData::stored($game, 'data'), ['title' => ['fr' => 'Trivia']]);

        $this->assertSame('Quiz', $game->getOriginal('data')['title']['fr']);
        $this->assertSame('Trivia', $game->data['title']['fr']);
    }

    public function test_a_value_with_a_getter_is_resolved_on_every_read()
    {
        $reads = 0;
        Game::$imageOptions = [
            'get' => function (mixed $item) use (&$reads) {
                $reads++;

                return $item;
            },
        ];
        $game = $this->storedGame($this->makeMedia(), $this->makeBlock());

        $game->data;
        $game->data;

        $this->assertSame(2, $reads);
    }
}
