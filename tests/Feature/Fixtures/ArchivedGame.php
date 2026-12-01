<?php

namespace Folklore\JsonData\Tests\Feature\Fixtures;

/**
 * A game of its own table, `archived_games`, that extends the games' model (#51).
 */
class ArchivedGame extends Game
{
    protected $table = 'archived_games';
}
