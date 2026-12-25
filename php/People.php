<?php

declare(strict_types=1);

namespace Factorio;

/** The three lists the game keeps in the root of the server: administrators, banned players and who may join. The game writes names in small letters. */
final class People
{
    public const array LISTS = ['admin', 'ban', 'white'];

    public function __construct(private readonly ServerFiles $files, private readonly Place $place) {}

    /** @return list<array{name: string, reason: string}>|null null: there is a file and it cannot be read */
    public function read(string $which): ?array
    {
        $text = $this->files->text($this->place->list($which), 8_000_000);
        if ($text === null || trim($text) === '') {
            return [];
        }
        $data = json_decode($text, true, 8);
        if (! is_array($data) || ! array_is_list($data)) {
            return null;
        }
        $all = [];
        foreach ($data as $one) {
            // A ban without a reason is only a name.
            $name = is_array($one) ? $one['username'] ?? null : $one;
            if (is_string($name) && $name !== '') {
                $reason = is_array($one) && is_string($one['reason'] ?? null) ? $one['reason'] : '';
                $all[strtolower($name)] = ['name' => mb_substr(mb_scrub($name), 0, 100), 'reason' => Say::line($reason, 300)];
            }
        }

        return array_values($all);
    }

    /** While the server is off: what is not known in an entry stays. */
    public function put(string $which, string $name, bool $in, string $reason = ''): void
    {
        $path = $this->place->list($which);
        $text = (string) $this->files->text($path, 8_000_000);
        $data = trim($text) === '' ? [] : json_decode($text, false, 8);
        throw_unless(is_array($data), new Refused('list_unreadable'));
        $name = strtolower($name);
        $is = fn (mixed $one): bool => is_string($entry = is_object($one) ? $one->username ?? null : $one) && strtolower($entry) === $name;
        if ($in && array_any($data, $is)) {
            return;
        }
        $data = array_values(array_filter($data, fn (mixed $one): bool => ! $is($one)));
        $in && $data[] = $which === 'ban' && $reason !== '' ? ['username' => $name, 'reason' => $reason] : $name;
        $this->files->write($path, (string) preg_replace_callback('/^ +/m', fn (array $gap): string => str_repeat(' ', intdiv(strlen($gap[0]), 2)), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))."\n");
    }
}
