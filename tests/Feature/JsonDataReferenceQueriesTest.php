<?php

namespace Folklore\JsonData\Tests\Feature;

use Folklore\JsonData\Exceptions\ReferenceNotAllowed;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\ModelReferences;
use Folklore\JsonData\ReferenceContext;
use Folklore\JsonData\ReferenceOperation;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Tests\Feature\Fixtures\CreatingPrizes;
use Folklore\JsonData\Tests\Feature\Fixtures\Media;
use Folklore\JsonData\Tests\Feature\Fixtures\Offer;
use Folklore\JsonData\Tests\Feature\Fixtures\Prize;
use Folklore\JsonData\Tests\Feature\Fixtures\PrizesExceptSecret;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The queries that resolve the references of a key in validation and when the pending
 * values are prepared: one per key, not one per value (#65, docs/json-data.md, "Validation
 * rules" and "When the model is saved").
 */
class JsonDataReferenceQueriesTest extends JsonDataTestCase
{
    private const int COUNT = 20;

    protected function setUp(): void
    {
        parent::setUp();

        JsonData::map(['prize' => [Prize::class, 'handle'], 'prizeid' => Prize::class]);
    }

    protected function tearDown(): void
    {
        Offer::$schema = null;
        CreatingPrizes::$prepared = [];

        parent::tearDown();
    }

    public function test_the_rule_resolves_the_references_of_a_key_with_one_query()
    {
        Offer::$schema = fn () => Json::object([
            'gallery' => Json::list(Json::reference('medias')->relation('medias')),
            'prizes' => Json::list(Json::reference('prize')),
        ]);
        $medias = $this->medias();
        $prizes = $this->prizes();
        $input = [
            // Identifiers and references of the key, mixed
            'gallery' => array_map(fn (Media $media) => $media->id % 2 === 0 ? $media->id : 'medias://'.$media->id, $medias),
            'prizes' => array_map(fn (Prize $prize) => $prize->handle, $prizes),
        ];

        [$errors, $queries] = $this->counting(fn () => $this->errors($input));

        $this->assertSame([], $errors);
        $this->assertSame(1, $this->selectsFrom('medias', $queries));
        $this->assertSame(1, $this->selectsFrom('prizes', $queries));
    }

    public function test_the_rule_still_fails_each_value_that_doesnt_resolve_or_isnt_allowed()
    {
        Offer::$schema = fn () => Json::object([
            'gallery' => Json::list(Json::reference('medias')->relation('medias')),
            'prizes' => Json::list(Json::reference('prize')->using(PrizesExceptSecret::class)),
        ]);
        $medias = $this->medias();
        $this->prizes();
        Prize::create(['handle' => 'secret']);

        $errors = $this->errors([
            'gallery' => [$medias[0]->id, 999, 'medias://'.$medias[1]->id, 'medias://998'],
            'prizes' => ['prize-1', 'secret', 'prize://missing', 'prize://prize-2'],
        ]);

        $this->assertSame(['gallery.1', 'gallery.3', 'prizes.1', 'prizes.2'], array_keys($errors));
    }

    public function test_saving_pending_references_of_a_key_prepares_them_with_one_query()
    {
        Offer::$schema = fn () => Json::object([
            'prizes' => Json::list(Json::reference('prize')),
        ]);
        $prizes = $this->prizes();
        $offer = new Offer(['handle' => 'offer']);
        // Identifiers and models: a reference of a mapped key is kept as it is, not pending
        $offer->data = ['prizes' => array_map(fn (Prize $prize) => $prize->id % 4 === 0 ? $prize : $prize->handle, $prizes)];

        [, $queries] = $this->counting(fn () => $offer->save());

        $this->assertSame(1, $this->selectsFrom('prizes', $queries));
        $this->assertSame(
            array_map(fn (Prize $prize) => 'prize://'.$prize->handle, $prizes),
            JsonData::stored($offer, 'data')['prizes'] ?? null,
        );
    }

    public function test_validating_on_save_doesnt_resolve_the_references_it_checks()
    {
        Offer::$schema = fn () => Json::object([
            'prizes' => Json::list(Json::reference('prize')),
        ])->validatesOnSave();
        $prizes = $this->prizes();
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['prizes' => array_map(fn (Prize $prize) => $prize->handle, $prizes)];

        [, $queries] = $this->counting(fn () => $offer->save());

        // The rules check the form of the stored value; preparing it looks the handles up
        $this->assertSame(1, $this->selectsFrom('prizes', $queries));
    }

    public function test_saving_pending_references_of_a_relation_prepares_them_with_one_query()
    {
        Offer::$schema = fn () => Json::object([
            'gallery' => Json::list(Json::reference('medias')->relation('medias')),
        ]);
        $medias = $this->medias();
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['gallery' => array_map(fn (Media $media) => $media->id, $medias)];

        [, $queries] = $this->counting(fn () => $offer->save());

        // The lookup of the identifiers; syncing the relation reads the ids it attaches apart
        $this->assertSame(1, $this->selectsFrom('medias', $queries));
        $this->assertSame(
            array_map(fn (Media $media) => 'medias://'.$media->id, $medias),
            JsonData::stored($offer, 'data')['gallery'] ?? null,
        );
        $this->assertCount(self::COUNT, $offer->medias()->get());
    }

    public function test_a_value_that_isnt_found_together_is_still_looked_up_on_its_own()
    {
        Offer::$schema = fn () => Json::object([
            'prizes' => Json::list(Json::reference('prizeid')),
        ]);
        $prize = Prize::create(['handle' => 'first']);
        $offer = new Offer(['handle' => 'offer']);
        // The batch finds the identifier as the column stores it, not with a leading zero
        $offer->data = ['prizes' => [$prize->id, '0'.$prize->id]];

        $offer->save();

        $this->assertSame(['prizeid://'.$prize->id, 'prizeid://'.$prize->id], JsonData::stored($offer, 'data')['prizes'] ?? null);
    }

    public function test_each_prepared_value_is_still_checked_with_allows()
    {
        Offer::$schema = fn () => Json::object([
            'prizes' => Json::list(Json::reference('prize')->using(PrizesExceptSecret::class)),
        ]);
        Prize::create(['handle' => 'first']);
        Prize::create(['handle' => 'secret']);
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['prizes' => ['first', 'secret']];

        $this->expectException(ReferenceNotAllowed::class);

        $offer->save();
    }

    /**
     * Only the lookup is grouped: each value is prepared, then allowed, in order, so a
     * handler whose `prepare()` creates a model doesn't create one after a refused value.
     */
    public function test_nothing_is_prepared_after_a_refused_value()
    {
        Offer::$schema = fn () => Json::object([
            'prizes' => Json::list(Json::reference('prize')->using(CreatingPrizes::class)),
        ]);
        Prize::create(['handle' => 'first']);
        Prize::create(['handle' => 'secret']);
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['prizes' => ['first', 'secret', 'new:created']];

        try {
            $offer->save();
            $this->fail('The secret prize was allowed.');
        } catch (ReferenceNotAllowed) {
        }

        $this->assertSame(['first', 'secret'], CreatingPrizes::$prepared);
        $this->assertFalse(Prize::query()->where('handle', 'created')->exists());
    }

    public function test_a_handler_that_creates_models_still_looks_up_the_others_together()
    {
        Offer::$schema = fn () => Json::object([
            'prizes' => Json::list(Json::reference('prize')->using(CreatingPrizes::class)),
        ]);
        $prizes = $this->prizes();
        $offer = new Offer(['handle' => 'offer']);
        $offer->data = ['prizes' => [...array_map(fn (Prize $prize) => $prize->handle, $prizes), 'new:created']];

        [, $queries] = $this->counting(fn () => $offer->save());

        $this->assertSame(1, $this->selectsFrom('prizes', $queries));
        $this->assertSame(
            [...array_map(fn (Prize $prize) => 'prize://'.$prize->handle, $prizes), 'prize://created'],
            JsonData::stored($offer, 'data')['prizes'] ?? null,
        );
    }

    /**
     * On a column that isn't unique, the batch keeps the first row of an identifier, as a
     * value looked up on its own with `first()` would.
     */
    public function test_on_a_column_that_isnt_unique_the_first_row_is_kept()
    {
        $first = Prize::create(['handle' => 'same']);
        Prize::create(['handle' => 'same']);
        $target = JsonData::target('prize');
        $this->assertNotNull($target);

        $found = (new ModelReferences)->resolveMany(['same'], new ReferenceContext(
            operation: ReferenceOperation::Write,
            key: 'prize',
            target: $target,
            ownerClass: Offer::class,
            owner: null,
            attribute: 'data',
        ));

        $this->assertSame($first->id, $found['same']->getKey());
        $this->assertSame(Prize::query()->where('handle', 'same')->first()?->getKey(), $found['same']->getKey());
    }

    /**
     * @return list<Media>
     */
    private function medias(): array
    {
        return array_map(fn () => $this->makeMedia(), range(1, self::COUNT));
    }

    /**
     * @return list<Prize>
     */
    private function prizes(): array
    {
        return array_map(fn (int $index) => Prize::create(['handle' => "prize-{$index}"]), range(1, self::COUNT));
    }

    /**
     * The result of a callback and the queries it ran.
     *
     * @return array{mixed, list<string>}
     */
    private function counting(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $result = $callback();
        } finally {
            DB::disableQueryLog();
        }

        return [$result, array_map(fn (array $query) => $query['query'], DB::getQueryLog())];
    }

    /**
     * The queries that read the rows of a table, as a handler looks them up.
     *
     * @param  list<string>  $queries
     */
    private function selectsFrom(string $table, array $queries): int
    {
        return count(array_filter(
            $queries,
            fn (string $query) => preg_match('/^select \* from [`"]?'.$table.'[`"]?(\s|$)/i', $query) === 1,
        ));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private function errors(array $input): array
    {
        return Validator::make($input, Json::rules(new Offer, 'data'))->errors()->toArray();
    }
}
