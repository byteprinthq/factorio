<?php

declare(strict_types=1);

namespace Factorio;

use Pterodactyl\Models\User;

/**
 * server-settings.json as a form. Each field says where its value really comes from: the file, or a variable of the egg, which writes it into the file
 * at every start. What is not known here stays in the file as it is.
 */
final class Sheet
{
    /** key => [group, kind, lowest, highest or most signs or choices, how the console calls it while the game runs] */
    private const array FIELDS = [
        'name' => ['about', 'text', null, 200, 'name'], 'description' => ['about', 'text', null, 1000, 'description'], 'tags' => ['about', 'list', null, 20, null], 'max_players' => ['about', 'number', 0, 65535, 'max-players'],
        'game_password' => ['who', 'secret'], 'require_user_verification' => ['who', 'switch', null, null, 'require-user-verification'], 'visibility.public' => ['who', 'switch', null, null, null], 'visibility.lan' => ['who', 'switch', null, null, null],
        'username' => ['who', 'text', null, 100, null], 'token' => ['who', 'secret'], 'password' => ['who', 'secret'],
        'allow_commands' => ['play', 'choice', null, ['true', 'admins-only', 'false'], 'allow-commands'], 'only_admins_can_pause_the_game' => ['play', 'switch', null, null, 'only-admins-can-pause'], 'auto_pause' => ['play', 'switch', null, null, null],
        'auto_pause_when_players_connect' => ['play', 'switch', null, null, 'auto-pause-when-players-connect'], 'afk_autokick_interval' => ['play', 'number', 0, 100_000, 'afk-auto-kick'], 'ignore_player_limit_for_returning_players' => ['play', 'switch', null, null, 'ignore-player-limit-for-returning-players'],
        'autosave_interval' => ['save', 'number', 0, 100_000, 'autosave-interval'], 'autosave_slots' => ['save', 'number', 1, 500, null], 'autosave_only_on_server' => ['save', 'switch', null, null, 'autosave-only-on-server'], 'non_blocking_saving' => ['save', 'switch', null, null, null],
        'max_upload_in_kilobytes_per_second' => ['net', 'number', 0, 10_000_000, 'max-upload-speed'], 'max_upload_slots' => ['net', 'number', 0, 1000, 'max-upload-slots'], 'minimum_latency_in_ticks' => ['net', 'number', 0, 1000, null], 'max_heartbeats_per_second' => ['net', 'number', 6, 240, null],
        'minimum_segment_size' => ['net', 'number', 1, 10_000, null], 'minimum_segment_size_peer_count' => ['net', 'number', 1, 10_000, null], 'maximum_segment_size' => ['net', 'number', 1, 10_000, null], 'maximum_segment_size_peer_count' => ['net', 'number', 1, 10_000, null],
    ];

    public const string ID = 'server';

    public function __construct(private readonly ServerFiles $files, private readonly Place $place, private readonly User $user) {}

    /** @return array<string, mixed> */
    public function show(): array
    {
        $path = $this->place->settings();
        $text = $this->files->text($path);
        $own = $text === null ? new \stdClass : self::decode($text);
        $plain = self::plain($this->files);
        $sheet = ['path' => $path, 'made' => $text !== null, 'readable' => $own !== null, 'sum' => sha1((string) $text), 'fields' => [], 'others' => [], 'back' => (new History($this->files))->last(self::ID)];
        if ($own === null) {
            return $sheet;
        }
        foreach (self::FIELDS as $key => $rule) {
            // A setting this version does not know yet is not offered.
            if (! self::there($own, $key) && ! self::there($plain, $key) && ! $this->place->bound->has("set.$key")) {
                continue;
            }
            $sheet['fields'][] = $this->field($key, $rule, self::there($own, $key) ? self::get($own, $key) : self::get($plain, $key));
        }
        foreach (get_object_vars($own) as $key => $value) {
            str_starts_with((string) $key, '_') || $key === 'visibility' || isset(self::FIELDS[$key]) || $sheet['others'][] = (string) $key;
        }

        return $sheet;
    }

    /** @param array<int, mixed> $rule @return array<string, mixed> */
    private function field(string $key, array $rule, mixed $value): array
    {
        [$group, $kind] = $rule;
        $bound = $this->place->bound->has("set.$key") ? "set.$key" : null;
        if ($bound !== null) {
            $value = $this->place->bound->value($bound);
        }
        $value = match ($kind) {
            'switch' => $value === true || $value === 'true' || $value === '1',
            'number' => is_numeric($value) ? (int) $value : null,
            'list' => array_values(array_filter(is_array($value) ? $value : [], is_string(...))),
            'choice' => is_bool($value) ? ($value ? 'true' : 'false') : (string) (is_scalar($value) ? $value : ''),
            default => is_scalar($value) ? (string) $value : '',
        };
        $secret = $kind === 'secret';

        return ['key' => $key, 'group' => $group, 'kind' => $kind, 'value' => $secret ? null : $value, 'set' => $secret ? ! in_array($value, ['', 'undefined'], true) : null, 'min' => $kind === 'number' ? $rule[2] : null, 'max' => in_array($kind, ['number', 'text', 'list'], true) ? $rule[3] : null,
            'choices' => $kind === 'choice' ? $rule[3] : null, 'live' => ($rule[4] ?? null) !== null, 'from' => $bound === null ? 'file' : 'variable', 'open' => $bound === null || $this->place->bound->open($bound, $this->user), 'why' => $bound === null ? null : $this->place->bound->refusal($bound, $this->user)];
    }

    /**
     * Writes only what changed. Everything is checked before the first change is made.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed> what was changed
     */
    public function save(array $values, ?string $sum, bool $back = false): array
    {
        $sheet = $this->show();
        throw_unless($sheet['readable'], new Refused('unreadable'));
        throw_if($sum !== null && $sum !== $sheet['sum'], new Refused('changed'));
        $fields = array_column($sheet['fields'], null, 'key');
        $changed = $old = [];
        foreach ($values as $key => $value) {
            // The way back never brings a setting that is no longer offered.
            if ($back && ! isset($fields[$key])) {
                continue;
            }
            $field = $fields[$key] ?? throw new Refused('value', 422, ['name' => mb_substr((string) $key, 0, 60)]);
            $value = self::checked($field, $value);
            if ($field['kind'] !== 'secret' && $value === $field['value']) {
                continue;
            }
            throw_unless($field['open'], new Refused($field['why'] ?? 'fixed', 403, ['name' => $key]));
            if ($field['from'] === 'variable') {
                throw_unless($this->place->bound->takes("set.$key", self::word($value)), new Refused('rule', 422, ['name' => $key]));
            }
            $changed[$key] = $value;
            $field['kind'] === 'secret' || $old[$key] = $field['value'];
        }
        if ($changed === []) {
            return [];
        }
        $text = $this->files->text($sheet['path']);
        throw_unless(sha1((string) $text) === $sheet['sum'], new Refused('changed'));
        $data = $text === null ? self::plain($this->files) : self::decode($text);
        foreach ($changed as $key => $value) {
            self::put($data, $key, $value);
        }
        $back || (new History($this->files))->keep(self::ID, $old);
        // Also what a variable gives stands in the file from now on, so that both say the same until the next start.
        $this->files->write($sheet['path'], self::encode($data));
        foreach ($changed as $key => $value) {
            $fields[$key]['from'] === 'variable' && $this->place->bound->set("set.$key", self::word($value));
        }

        return $changed;
    }

    /**
     * What the game takes over at once through its console. A password never goes this way: the console is written down.
     *
     * @param  array<string, mixed>  $changed
     * @return list<string> the names the game took
     */
    public static function live(Console $console, array $changed): array
    {
        $took = [];
        foreach ($changed as $key => $value) {
            $name = self::FIELDS[$key][4] ?? null;
            if ($name === null) {
                continue;
            }
            $value = self::word($value);
            $command = trim('/config set '.$name.' '.Say::line($value, 1000));
            $good = $console->ask($command, fn (array $new): ?bool => self::taken($new, $command), 3);
            $good === true && $took[] = $key;
        }

        return $took;
    }

    /**
     * The console repeats the command and then answers in one line; when it does not take the value, a line with what it expects follows.
     *
     * @param  list<string>  $lines
     */
    public static function taken(array $lines, string $command): ?bool
    {
        $lines = array_values(array_filter($lines, fn (string $line): bool => trim($line) !== '' && $line !== $command));
        if (array_any($lines, fn (string $line): bool => preg_match('/^<[\w\/ -]+> - |^Value is not valid|^User verification must be/', $line) === 1)) {
            return false;
        }

        return array_any($lines, fn (string $line): bool => preg_match('/^(?:Server |AFK |Autosave |Allow |Only admins |Number of |Maximum |Upload |Ignore |Auto pause |User verification |The server )/', $line) === 1) ? true : null;
    }

    /** @param array<string, mixed> $field */
    private static function checked(array $field, mixed $value): bool|int|string|array
    {
        $bad = new Refused('value', 422, ['name' => $field['key']]);
        switch ($field['kind']) {
            case 'switch':
                throw_unless(is_bool($value), $bad);

                return $value;
            case 'number':
                throw_unless(is_int($value) && $value >= $field['min'] && $value <= $field['max'], $bad);

                return $value;
            case 'choice':
                throw_unless(is_string($value) && in_array($value, $field['choices'], true), $bad);

                return $value;
            case 'list':
                throw_unless(is_array($value) && array_is_list($value) && count($value) <= $field['max'] && array_all($value, fn (mixed $one): bool => is_string($one) && $one !== '' && mb_strlen($one) <= 60 && preg_match('/[\x00-\x1f\x7f]/', $one) !== 1), $bad);

                return $value;
        }
        $value ??= '';
        throw_unless(is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= ($field['kind'] === 'secret' ? 100 : $field['max']) && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1, $bad);

        return $value;
    }

    private static function word(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_array($value) ? implode(' ', $value) : (string) $value);
    }

    private static function there(\stdClass $in, string $key): bool
    {
        [$one, $two] = explode('.', $key) + [1 => null];

        return $two === null ? property_exists($in, $one) : is_object($in->{$one} ?? null) && property_exists($in->{$one}, $two);
    }

    private static function get(\stdClass $in, string $key): mixed
    {
        [$one, $two] = explode('.', $key) + [1 => null];

        return $two === null ? $in->{$one} ?? null : $in->{$one}->{$two} ?? null;
    }

    private static function put(\stdClass $in, string $key, mixed $value): void
    {
        [$one, $two] = explode('.', $key) + [1 => null];
        if ($two === null) {
            $in->{$one} = $value;
        } else {
            is_object($in->{$one} ?? null) || $in->{$one} = new \stdClass;
            $in->{$one}->{$two} = $value;
        }
    }

    private static function plain(ServerFiles $files): \stdClass
    {
        return json_decode((string) json_encode(Plain::of('server', $files)));
    }

    private static function decode(string $text): ?\stdClass
    {
        $data = json_decode(str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text, false, 64);

        return $data instanceof \stdClass ? $data : null;
    }

    private static function encode(\stdClass $data): string
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        // Two spaces, as in the example of the game.
        return (string) preg_replace_callback('/^ +/m', fn (array $gap): string => str_repeat(' ', intdiv(strlen($gap[0]), 2)), $json)."\n";
    }
}
