<?php

declare(strict_types=1);

namespace Scanner\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Something that was found.
 *
 * @property int $id
 * @property int $server_id
 * @property string $mark
 * @property string|null $path nothing: the start command or the use of the server; "?": the egg hides its name
 * @property string|null $inside
 * @property int $places
 * @property string $rule
 * @property string $level sure, likely, hint
 * @property string|null $name
 * @property string|null $proof
 * @property string|null $sum
 * @property string $state open, away, fine, gone, deleted
 * @property string|null $away_id
 * @property int|null $look_id
 * @property int|null $user_id
 * @property CarbonImmutable|null $told_at
 * @property CarbonImmutable $first_at
 * @property CarbonImmutable $last_at
 * @property CarbonImmutable|null $done_at
 * @property Server|null $server
 * @property User|null $user
 */
final class Find extends Model
{
    public $timestamps = false;

    protected $table = 'scanner_finds';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['told_at' => 'immutable_datetime', 'first_at' => 'immutable_datetime', 'last_at' => 'immutable_datetime', 'done_at' => 'immutable_datetime'];
    }

    public static function markOf(?string $path, string $rule): string
    {
        return md5($path."\0".$rule);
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

    /** A file that can be put aside: it has a name we know. */
    public function isFile(): bool
    {
        return $this->path !== null && $this->path !== '?';
    }
}
