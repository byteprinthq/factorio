<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Support\Facades\Validator;
use Pterodactyl\Contracts\Servers\UpdatesServerVariable;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Where a setting of the game really lives. An egg may write a value into the settings file at every start, or give it to the program on the
 * command line; then a change in the file alone is gone after the next start. This finds the variable behind a setting and changes that.
 */
final readonly class Bound
{
    /** What the program calls its options. */
    private const array OPTIONS = ['save' => 'start-server', 'settings' => 'server-settings', 'map_gen' => 'map-gen-settings', 'map' => 'map-settings', 'mods' => 'mod-directory',
        'admin' => 'server-adminlist', 'ban' => 'server-banlist', 'white' => 'server-whitelist'];

    /**
     * @param  array<string, string>  $templates  setting => its value with the {{NAMES}} of variables in it, wherever the egg gives it
     * @param  array<string, string>  $values  name of a variable => value
     * @param  array<string, EggVariable>  $variables
     */
    private function __construct(private Server $server, private array $templates, private array $values, private array $variables) {}

    public static function of(Server $server): self
    {
        $values = ['SERVER_PORT' => (string) $server->allocation?->port, 'SERVER_IP' => (string) $server->allocation?->ip, 'SERVER_MEMORY' => (string) $server->memory];
        $variables = [];
        foreach ($server->resolvedVariables() as $variable) {
            $values[$variable->env_variable] = (string) ($variable->server_value ?? $variable->default_value);
            $variables[$variable->env_variable] = $variable;
        }
        return new self($server, self::inCommand((string) $server->startup) + self::inFile((string) $server->egg->inherit_config_files), $values, $variables);
    }

    /** @return array<string, string> */
    public static function inCommand(string $command): array
    {
        $found = [];
        foreach (self::OPTIONS as $setting => $name) {
            // The last one counts: the command first makes a missing save and then starts it.
            if (preg_match_all('/(?:^|\s)--'.$name.'(?:\s+|=)(?:"([^"]*)"|\'([^\']*)\'|([^\s"\';-][^\s"\';]*))/', $command, $all, PREG_SET_ORDER) > 0) {
                $last = end($all);
                $found[$setting] = (string) end($last);
            }
        }

        return $found;
    }

    /** @return array<string, string> what the egg writes into server-settings.json at every start, as "set.<name>" */
    public static function inFile(string $rules): array
    {
        $all = json_decode($rules, true);
        $found = [];
        foreach (is_array($all) ? $all : [] as $file => $about) {
            if (basename((string) $file) !== 'server-settings.json' || ! is_array($about['find'] ?? null)) {
                continue;
            }
            foreach ($about['find'] as $key => $value) {
                if (! is_scalar($value)) {
                    continue;
                }
                $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                $value = preg_replace('/\{\{\s*(?:server\.build\.)?(?:env|environment)\.(\w+)\s*\}\}/', '{{$1}}', $value);
                $found["set.$key"] = (string) preg_replace('/\{\{\s*server\.build\.(?:default\.port|port)\s*\}\}/', '{{SERVER_PORT}}', (string) $value);
            }
        }

        return $found;
    }

    /** A variable by its own name, for what is no setting of the game: the version the egg installs. */
    public function named(string $name): ?string
    {
        return isset($this->variables[$name]) ? $this->values[$name] : null;
    }

    public function setNamed(string $name, string $value, User $user): bool
    {
        $variable = $this->variables[$name] ?? null;
        if ($variable === null || ! $user->can('startup.update', $this->server) || ! $user->root_admin && ! ($variable->user_editable && $variable->user_viewable)
            || Validator::make(['value' => $value], ['value' => (string) $variable->rules])->fails()) {
            return false;
        }
        app(UpdatesServerVariable::class)->update($this->server, $variable->id, $value);
        $this->server->unsetRelations();

        return true;
    }

    /** Whether the egg gives this value, so that the file is not asked. */
    public function has(string $setting): bool
    {
        return isset($this->templates[$setting]);
    }

    public function value(string $setting): ?string
    {
        return $this->has($setting) ? strtr($this->templates[$setting], $this->names()) : null;
    }

    /** The one variable that decides this value; null when the egg writes a fixed value or puts several together. */
    private function variable(string $setting): ?EggVariable
    {
        if (preg_match_all('/\{\{(\w+)\}\}/', $this->templates[$setting] ?? '', $all) !== 1) {
            return null;
        }

        return $this->variables[$all[1][0]] ?? null;
    }

    /** May this person change it? A value the owner of the panel keeps for themselves stays theirs. */
    public function open(string $setting, User $user): bool
    {
        return $this->refusal($setting, $user) === null;
    }

    /** Why not: "fixed", the owner of the panel keeps it; "startup", the panel's own right for the values of the start is missing. */
    public function refusal(string $setting, User $user): ?string
    {
        if (! $this->has($setting)) {
            return null;
        }
        $variable = $this->variable($setting);
        if ($variable === null || ! $user->root_admin && ! ($variable->user_editable && $variable->user_viewable)) {
            return 'fixed';
        }

        return $user->can('startup.update', $this->server) ? null : 'startup';
    }

    /** Whether the variable takes this value, by the rules the egg has for it. */
    public function takes(string $setting, string $value): bool
    {
        [$variable, $inner] = $this->inner($setting, $value);

        return $variable !== null && $inner !== null && Validator::make(['value' => $inner], ['value' => (string) $variable->rules])->passes();
    }

    /** Asked before: open() and takes(). */
    public function set(string $setting, string $value): void
    {
        [$variable, $inner] = $this->inner($setting, $value);
        throw_if($variable === null || $inner === null, new Refused('fixed'));
        app(UpdatesServerVariable::class)->update($this->server, $variable->id, $inner);
        $this->server->unsetRelations();
    }

    /**
     * "my.wld" for "{{WORLD_NAME}}.wld" means the variable has to be "my".
     *
     * @return array{EggVariable|null, string|null}
     */
    private function inner(string $setting, string $value): array
    {
        $variable = $this->variable($setting);
        if ($variable === null) {
            return [null, null];
        }
        [$before, $after] = explode('{{'.$variable->env_variable.'}}', $this->templates[$setting], 2);

        return [$variable, str_starts_with($value, $before) && str_ends_with($value, $after) && strlen($value) >= strlen($before.$after)
            ? substr($value, strlen($before), strlen($value) - strlen($before.$after)) : null];
    }

    /** @return array<string, string> */
    private function names(): array
    {
        $all = [];
        foreach ($this->values as $name => $value) {
            $all['{{'.$name.'}}'] = $value;
        }

        return $all;
    }
}
