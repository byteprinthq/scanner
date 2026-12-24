<?php

declare(strict_types=1);

namespace Scanner\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One look at the files of one server.
 *
 * @property int $id
 * @property int $server_id
 * @property int $node_id
 * @property int|null $user_id
 * @property string $why button, change, install, night
 * @property bool $whole
 * @property string $status waiting, running, done, failed
 * @property string $step listing, scanning, reading, ending
 * @property string|null $job
 * @property int $tries
 * @property int $files
 * @property int $done
 * @property int $total
 * @property int $left_out
 * @property int $fresh new finds
 * @property bool $clamav
 * @property bool $early
 * @property bool $proven the program on the node saw our test archive and read everything
 * @property string|null $problem
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $touched_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable $created_at
 * @property Server|null $server
 * @property User|null $user
 */
final class Look extends Model
{
    public const array OPEN = ['waiting', 'running'];

    public $timestamps = false;

    protected $table = 'scanner_looks';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['whole' => 'boolean', 'clamav' => 'boolean', 'early' => 'boolean', 'proven' => 'boolean', 'started_at' => 'immutable_datetime', 'touched_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
