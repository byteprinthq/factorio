<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * Work on one server that takes a while: another version of the program, mods, a new map or a picture of one.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property string $kind version, mods, map, preview
 * @property string|null $was
 * @property string $version what comes: a version, the name of a save, how many mods
 * @property string $step
 * @property string $state running, done, failed, undone, halted
 * @property string|null $why
 * @property array<string, mixed>|null $data
 * @property int $tries
 * @property int $beat
 * @property int $made
 */
final class Change extends Model
{
    /** A step that said nothing for so long has lost its worker. */
    public const int QUIET = 420;

    /** Steps that wait for something and are looked at again and again; that is no failed try. */
    public const array WAITS = ['fetch', 'wait'];

    protected $table = 'factorio_changes';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    public static function runs(Server $server): bool
    {
        return self::query()->where('server_id', $server->id)->where('state', 'running')->exists();
    }

    public static function last(Server $server, string ...$kinds): ?self
    {
        return self::query()->where('server_id', $server->id)->whereIn('kind', $kinds)->latest('id')->first();
    }

    /** @param array<string, mixed> $data */
    public static function begin(Server $server, int $user, string $kind, string $step, ?string $was, string $version, array $data = []): self
    {
        // A change that stopped half way comes first; what it left has to be put right before anything else is moved.
        throw_if(self::query()->where('server_id', $server->id)->where('state', 'halted')->exists(), new Refused('halted'));

        return self::query()->create(['server_id' => $server->id, 'user_id' => $user, 'kind' => $kind, 'was' => $was, 'version' => $version, 'step' => $step, 'state' => 'running', 'data' => $data, 'beat' => time(), 'made' => time()]);
    }

    /** Where what was there before is kept. */
    public function old(): string
    {
        return ServerFiles::OURS."/before-$this->id";
    }

    /** @param array<string, mixed> $facts */
    public function remember(array $facts): void
    {
        $this->forceFill(['data' => array_replace($this->data ?? [], $facts), 'beat' => time()])->save();
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        $data = $this->data ?? [];

        return ['id' => $this->id, 'kind' => $this->kind, 'was' => $this->was, 'version' => $this->version, 'step' => $this->step, 'state' => $this->state, 'why' => $this->why, 'about' => (object) ($data['about'] ?? []), 'at' => (int) $this->made,
            'got' => $data['got'] ?? 0, 'size' => $data['size'] ?? 0, 'files' => count($data['files'] ?? []), 'done' => $data['at'] ?? 0, 'said' => $data['said'] ?? null];
    }
}
