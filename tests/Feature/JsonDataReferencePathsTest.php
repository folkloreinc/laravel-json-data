<?php

namespace Folklore\JsonData\Tests\Feature;

use Folklore\JsonData\Exceptions\InvalidJsonData;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\PathPattern;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Tests\Feature\Fixtures\Game;
use Folklore\JsonData\Tests\Feature\Fixtures\LegacyOffer;
use Folklore\JsonData\Tests\Feature\Fixtures\Offer;
use Folklore\JsonData\Tests\Feature\Fixtures\Prize;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * JsonData::referencePaths(): the reference paths declared for a JSON attribute, whatever
 * declares them (docs/json-data.md, "Reading the declared paths", #42).
 */
class JsonDataReferencePathsTest extends JsonDataTestCase
{
    protected function tearDown(): void
    {
        LegacyOffer::$references = [];

        parent::tearDown();
    }

    public function test_it_reads_the_paths_of_a_schema()
    {
        JsonData::map(['prize' => [Prize::class, 'handle']]);

        $this->assertSame([
            ['relation' => 'medias', 'key' => 'medias', 'paths' => ['image.*', 'gallery.*', 'body.**'], 'patterns' => [['path' => 'image.*', 'when' => []], ['path' => 'gallery.*', 'when' => []], ['path' => 'body.**', 'when' => []]]],
            ['relation' => 'prizes', 'key' => 'prize', 'paths' => ['prizes.*.prize'], 'patterns' => [['path' => 'prizes.*.prize', 'when' => []]]],
            ['relation' => null, 'key' => 'prize', 'paths' => ['source', 'body.**'], 'patterns' => [['path' => 'source', 'when' => []], ['path' => 'body.**', 'when' => []]]],
        ], JsonData::referencePaths(new Offer, 'data'));
    }

    public function test_it_reads_the_paths_of_the_declarations_hook()
    {
        $this->assertSame([
            ['relation' => 'medias', 'key' => null, 'paths' => ['image.*', 'questions.*.choices.*.image'], 'patterns' => [['path' => 'image.*', 'when' => []], ['path' => 'questions.*.choices.*.image', 'when' => []]]],
            ['relation' => 'blocks', 'key' => null, 'paths' => ['blocks.*'], 'patterns' => [['path' => 'blocks.*', 'when' => []]]],
            ['relation' => 'prizes', 'key' => null, 'paths' => ['prizes.*.prize'], 'patterns' => [['path' => 'prizes.*.prize', 'when' => []]]],
        ], JsonData::referencePaths(new Game, 'data'));
    }

    public function test_the_paths_of_a_relation_are_grouped_by_key()
    {
        JsonData::map(['prize' => [Prize::class, 'handle'], 'prizes' => Prize::class]);
        LegacyOffer::$references = [
            'source' => ['relation' => 'prizes', 'key' => 'prize'],
            'prizes.*.prize' => ['relation' => 'prizes', 'key' => 'prizes'],
            'winner' => ['relation' => 'prizes', 'key' => 'prize', 'lazy' => true],
            'related' => ['key' => 'prize'],
            'image' => ['relation' => fn () => 'medias'],
        ];

        $this->assertSame([
            ['relation' => 'prizes', 'key' => 'prize', 'paths' => ['source', 'winner'], 'patterns' => [['path' => 'source', 'when' => []], ['path' => 'winner', 'when' => []]]],
            ['relation' => 'prizes', 'key' => 'prizes', 'paths' => ['prizes.*.prize'], 'patterns' => [['path' => 'prizes.*.prize', 'when' => []]]],
            ['relation' => null, 'key' => 'prize', 'paths' => ['related'], 'patterns' => [['path' => 'related', 'when' => []]]],
            ['relation' => null, 'key' => null, 'paths' => ['image'], 'patterns' => [['path' => 'image', 'when' => []]]],
        ], JsonData::referencePaths(new LegacyOffer, 'data'));
    }

    /**
     * #58: the paths of a union are plain, and its conditions are beside them, as data.
     */
    public function test_the_paths_of_a_union_have_their_conditions_beside_them()
    {
        Offer::$schema = fn () => Json::object([
            'blocks' => Json::list(Json::union('type', [
                'image' => Json::object(['media' => Json::reference('medias')->relation('medias')]),
                'gallery' => Json::object(['media' => Json::reference('medias')->relation('medias')]),
                'text' => Json::object(['body' => Json::string()]),
                'cover' => Json::object(['media' => Json::reference('medias')->relation('medias')->properties(['crop' => Json::any()])]),
            ])),
            'logo' => Json::reference('medias')->relation('medias'),
        ]);
        $image = [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image', 'gallery']]];
        $cover = [['at' => 'blocks.*', 'key' => 'type', 'in' => ['cover']]];

        try {
            $paths = JsonData::referencePaths(new Offer, 'data');
        } finally {
            Offer::$schema = null;
        }

        $this->assertSame([[
            'relation' => 'medias',
            'key' => 'medias',
            'paths' => ['blocks.*.media', 'blocks.*.media.id', 'logo'],
            'patterns' => [
                ['path' => 'blocks.*.media', 'when' => $image],
                ['path' => 'blocks.*.media', 'when' => $cover],
                ['path' => 'blocks.*.media.id', 'when' => $cover],
                ['path' => 'logo', 'when' => []],
            ],
        ]], $paths);

        $data = ['logo' => 'medias://1', 'blocks' => [
            ['type' => 'image', 'media' => 'medias://2'],
            ['type' => 'text', 'media' => 'medias://3'],
            ['type' => 'cover', 'media' => ['id' => 'medias://4', 'crop' => []]],
        ]];
        $this->assertSame(
            ['logo', 'blocks.0.media', 'blocks.2.media', 'blocks.2.media.id'],
            PathPattern::matching($paths[0]['patterns'], $data),
        );
    }

    /**
     * #58: the declarations hook gives a union's conditions with the `when` option, which
     * the cast applies as it applies a schema's.
     */
    public function test_the_hook_declares_conditions_with_when()
    {
        $media = $this->makeMedia();
        LegacyOffer::$references = [
            'blocks.*.media' => ['relation' => 'medias', 'when' => [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]]],
        ];

        $offer = new LegacyOffer(['handle' => 'offer']);
        $offer->data = ['blocks' => [['type' => 'image', 'media' => $media], ['type' => 'text', 'media' => 'not a reference']]];
        $offer->save();

        $this->assertSame(
            ['blocks' => [['type' => 'image', 'media' => 'medias://'.$media->id], ['type' => 'text', 'media' => 'not a reference']]],
            json_decode((string) $offer->getAttributes()['data'], true),
        );
        $this->assertTrue($offer->fresh()?->data['blocks'][0]['media']->is($media));
        $this->assertSame([$media->id], $offer->medias()->pluck('medias.id')->all());
        $this->assertSame([[
            'relation' => 'medias',
            'key' => null,
            'paths' => ['blocks.*.media'],
            'patterns' => [['path' => 'blocks.*.media', 'when' => [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]]]],
        ]], JsonData::referencePaths($offer, 'data'));
    }

    /**
     * #58: a condition of the hook that can't apply, after `**`, is refused instead of
     * being ignored.
     */
    public function test_a_condition_of_the_hook_after_a_recursive_segment_is_refused()
    {
        LegacyOffer::$references = [
            'body.**' => ['relation' => 'medias', 'when' => [['at' => 'body.**', 'key' => 'type', 'in' => ['image']]]],
        ];

        $this->expectException(InvalidJsonData::class);
        $this->expectExceptionMessage('under `**`');

        JsonData::referencePaths(new LegacyOffer, 'data');
    }

    public function test_a_column_without_declarations_has_no_paths()
    {
        $this->assertSame([], JsonData::referencePaths(new Offer, 'meta'));
    }

    public function test_the_hook_is_given_the_stored_value_or_the_given_one()
    {
        $model = new class extends Model
        {
            protected $casts = ['data' => JsonDataCast::class];
        };
        JsonData::declareUsing(fn (Model $declared, string $attribute, mixed $value) => $declared::class === $model::class
            ? ['references' => is_array($value) && ($value['type'] ?? null) === 'video' ? ['poster' => 'medias'] : ['image' => 'medias']]
            : null);

        $this->assertSame([['relation' => 'medias', 'key' => null, 'paths' => ['image'], 'patterns' => [['path' => 'image', 'when' => []]]]], JsonData::referencePaths($model, 'data'));

        $model->setRawAttributes(['data' => json_encode(['type' => 'video'])]);
        $this->assertSame([['relation' => 'medias', 'key' => null, 'paths' => ['poster'], 'patterns' => [['path' => 'poster', 'when' => []]]]], JsonData::referencePaths($model, 'data'));
        $this->assertSame(
            [['relation' => 'medias', 'key' => null, 'paths' => ['image'], 'patterns' => [['path' => 'image', 'when' => []]]]],
            JsonData::referencePaths($model, 'data', ['type' => 'image']),
        );
    }

    public function test_an_attribute_that_is_not_cast_throws()
    {
        $this->expectException(InvalidArgumentException::class);

        JsonData::referencePaths(new Game, 'title_fr');
    }
}
