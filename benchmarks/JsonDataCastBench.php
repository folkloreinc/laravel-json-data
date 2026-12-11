<?php

namespace Folklore\JsonData\Benchmarks;

use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\PathPattern;
use Folklore\JsonData\Support\Paths;
use Folklore\JsonData\Tests\DeclaresJsonData;
use Folklore\JsonData\Tests\Feature\Fixtures\Media;
use Folklore\JsonData\Tests\Feature\JsonDataTestCase;
use Illuminate\Database\Eloquent\Model;

/**
 * Times what the cast does with every path of a value, on a page of nested blocks (about
 * 60 paths per block) and a declaration of a dozen patterns, some under conditions, as a
 * site's admin reads and writes it. Not a test: run it on its own and compare the medians
 * before and after a change.
 *
 *     composer bench
 *     BENCH_BLOCKS=5 BENCH_ROUNDS=200 composer bench
 *
 * BENCH_BLOCKS (20) sets the number of blocks, BENCH_ROUNDS (50) the number of rounds.
 */
final class JsonDataCastBench extends JsonDataTestCase
{
    public function test_benchmark(): void
    {
        $blocks = (int) (getenv('BENCH_BLOCKS') ?: 20);
        $rounds = (int) (getenv('BENCH_ROUNDS') ?: 50);

        $medias = [];
        for ($i = 0; $i < 10; $i++) {
            $medias[] = Media::create(['name' => 'media '.$i]);
        }
        $page = new BenchPage;
        $page->forceFill(['handle' => 'bench', 'data' => self::data($medias, $blocks)])->save();
        $attributes = $page->getAttributes();
        $fresh = fn (): BenchPage => (new BenchPage)->newFromBuilder($attributes);

        $value = JsonData::stored($fresh(), 'data');
        $patterns = array_merge(...array_column(JsonData::referencePaths($fresh(), 'data'), 'patterns'));
        $paths = Paths::all($value);

        $results = [
            'Paths::matching (all patterns)' => self::time($rounds, fn () => Paths::matching(
                array_map(PathPattern::from(...), $patterns),
                $value,
                $paths,
            )),
            'JsonData::load (1 model)' => self::time($rounds, function () use ($fresh) {
                JsonData::load([$fresh()]);
            }),
            'first read, after load' => self::time($rounds, function () use ($fresh) {
                $model = $fresh();
                JsonData::load([$model]);

                return $model->data;
            }, subtract: fn () => JsonData::load([$fresh()])),
            'JsonData::references' => self::time($rounds, fn () => JsonData::references($fresh())),
            'JsonData::withUnresolvedReferences' => self::time($rounds, function () use ($fresh) {
                $model = $fresh();
                JsonData::load([$model]);

                return JsonData::withUnresolvedReferences($model, 'data');
            }, subtract: fn () => JsonData::load([$fresh()])),
            'syncRelations (pretend)' => self::time($rounds, fn () => JsonDataCast::syncRelations($fresh(), pretend: true)),
            'assign the resolved value back' => self::time($rounds, function () use ($fresh) {
                $model = $fresh();
                JsonData::load([$model]);
                $model->data = $model->data;
            }, subtract: function () use ($fresh) {
                $model = $fresh();
                JsonData::load([$model]);

                return $model->data;
            }),
        ];

        fwrite(STDOUT, sprintf("\n%d paths, %d patterns, %d rounds (median, ms)\n", count($paths), count($patterns), $rounds));
        foreach ($results as $name => $ms) {
            fwrite(STDOUT, sprintf("  %-36s %8.3f\n", $name, $ms));
        }

        $this->addToAssertionCount(1);
    }

    /**
     * The median time of a callback, in milliseconds, less the median time of another.
     */
    private static function time(int $rounds, \Closure $callback, ?\Closure $subtract = null): float
    {
        $callback();
        $times = [];
        for ($i = 0; $i < $rounds; $i++) {
            $start = hrtime(true);
            $callback();
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        sort($times);
        $median = $times[intdiv(count($times), 2)];

        return is_null($subtract) ? $median : $median - self::time($rounds, $subtract);
    }

    /**
     * A page of nested blocks: localized texts, medias, sub-blocks, links to other pages.
     *
     * @param  list<Media>  $medias
     * @return array<string, mixed>
     */
    private static function data(array $medias, int $blocks): array
    {
        $media = fn (int $i) => 'medias://'.$medias[$i % count($medias)]->getKey();
        $text = fn (string $text) => ['fr' => $text.' (fr)', 'en' => $text.' (en)'];
        $types = ['text', 'image', 'video', 'gallery', 'quote'];

        $data = [
            'title' => $text('Title'),
            'description' => $text('Description'),
            'image' => ['fr' => $media(0), 'en' => $media(1)],
            'share' => ['image' => $media(2), 'title' => $text('Share')],
            'credits' => [
                ['role' => $text('Text'), 'name' => 'Someone', 'image' => $media(3)],
                ['role' => $text('Photos'), 'name' => 'Someone else', 'image' => $media(4)],
            ],
            'blocks' => [],
        ];
        for ($i = 0; $i < $blocks; $i++) {
            $type = $types[$i % count($types)];
            $block = [
                'id' => 'block-'.$i,
                'type' => $type,
                'title' => $text('Block '.$i),
                'body' => ['fr' => ['content' => '<p>Texte</p>', 'image' => $media($i)], 'en' => ['content' => '<p>Text</p>']],
                'media' => $media($i),
                'settings' => ['width' => 'wide', 'theme' => 'dark', 'align' => 'center'],
                'items' => [],
            ];
            for ($j = 0; $j < 4; $j++) {
                $block['items'][] = [
                    'type' => $j % 2 === 0 ? 'image' : 'text',
                    'image' => $media($i + $j),
                    'caption' => $text('Caption '.$j),
                    'link' => ['url' => 'https://example.com/'.$j, 'label' => $text('Link')],
                ];
            }
            $data['blocks'][] = $block;
        }

        return $data;
    }
}

/**
 * A page whose blocks reference medias at a dozen paths, some under conditions.
 */
class BenchPage extends Model implements DeclaresJsonData
{
    protected $table = 'pages';

    protected $guarded = [];

    protected $casts = [
        'data' => JsonDataCast::class,
    ];

    public function jsonDataReferences(string $attribute, mixed $value, array $attributes): array
    {
        return [
            'image.*' => 'medias',
            'share.image' => 'medias',
            'credits.*.image' => 'medias',
            'blocks.*.media' => [
                'relation' => 'medias',
                'when' => [['at' => 'blocks.*', 'key' => 'type', 'in' => ['image', 'video', 'gallery']]],
            ],
            'blocks.*.items.*.image' => [
                'relation' => 'medias',
                'when' => [['at' => 'blocks.*.items.*', 'key' => 'type', 'in' => ['image']]],
            ],
            'blocks.*.body.**' => ['relation' => 'medias'],
            'blocks.*.background' => 'medias',
            'blocks.*.items.*.video' => 'medias',
            'blocks.*.items.*.thumbnail' => 'medias',
            'blocks.*.author.image' => 'medias',
            'header.image' => 'medias',
            'footer.image' => 'medias',
        ];
    }

    public function jsonDataColumns(string $attribute, mixed $value, array $attributes): array
    {
        return [];
    }

    public function medias()
    {
        return $this->morphToMany(Media::class, 'mediable', 'mediables');
    }
}
