<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Something that happens on a server at a time: a restart, a save, a copy of the save or a message; once, or on chosen days.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property int|null $at Unix time of the next one; null: it stopped by itself, see note
 * @property string $what restart, save, copy, message
 * @property string|null $clock "05:00", then it comes again
 * @property string|null $days "1" for Monday to "7" for Sunday, one after the other
 * @property string|null $zone the time zone "clock" is meant in
 * @property string|null $message
 * @property list<int>|null $said the warnings already given
 * @property string|null $note why it did not happen or stopped
 */
final class Plan extends Model
{
    public const array KINDS = ['restart', 'save', 'copy', 'message'];

    /** Minutes before a restart at which the people in the game are told. */
    public const array WARNINGS = [30, 15, 10, 5, 1];

    /** So many for one server. */
    public const int MOST = 20;

    protected $table = 'factorio_plans';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['said' => 'array'];
    }

    public function user(): ?User
    {
        return User::query()->find($this->user_id);
    }

    /** The next time the clock shows this on one of the days, in that zone. */
    public static function next(string $clock, string $days, string $zone, int $after): int
    {
        $from = (new \DateTimeImmutable("@$after"))->setTimezone(new \DateTimeZone($zone));
        [$hour, $minute] = array_map(intval(...), explode(':', $clock));
        for ($n = 0; $n < 9; $n++) {
            // From noon on, so that a day of 23 or 25 hours is still counted as one.
            $day = $from->setTime(12, 0)->modify("+$n day")->setTime($hour, $minute);
            if ($day->getTimestamp() > $after && str_contains($days, $day->format('N'))) {
                return $day->getTimestamp();
            }
        }
        throw new \LogicException('No day was chosen.');
    }

    /** Warnings that lie before now are not said at all. @return list<int> */
    public static function past(int $at): array
    {
        return array_values(array_filter(self::WARNINGS, fn (int $one): bool => $one * 60 > $at - time() + 30));
    }

    /** @return list<array<string, mixed>> */
    public static function shown(Server $server): array
    {
        return self::query()->where('server_id', $server->id)->orderByRaw('at is null')->orderBy('at')->limit(self::MOST)->get()->map(fn (self $one): array => ['id' => $one->id, 'what' => $one->what, 'at' => $one->at === null ? null : (int) $one->at, 'clock' => $one->clock, 'days' => $one->days,
            'zone' => $one->zone, 'message' => $one->message ?? '', 'note' => $one->note])->all();
    }
}
