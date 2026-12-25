<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * The account of the mod portal a person gave for one server. The portal hands out mods only to somebody who owns the game. The key is kept
 * encrypted, never leaves the panel again and is only ever sent to mods.factorio.com.
 *
 * @property int $server_id
 * @property string $name
 * @property string $token
 */
final class Account extends Model
{
    protected $table = 'factorio_accounts';

    protected $primaryKey = 'server_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted'];
    }

    public static function of(Server $server): ?self
    {
        return self::query()->find($server->id);
    }

    /** @return array{username: string, token: string}|null null: the panel got another key since, so nobody can read it any more */
    public function sign(): ?array
    {
        return rescue(fn (): array => ['username' => $this->name, 'token' => $this->token], null, false);
    }
}
