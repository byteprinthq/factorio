<?php

// A server and an egg of our own on the real panel and a real node, for panel.php. The server is game.py, which only pretends to be the game.
// Whatever begins with factx-, "Factorio test" and the settings of this extension are ours and go away at the end.
declare(strict_types=1);

namespace Plans {
    /** A stand-in for the extension Plans: what the test sets, else open and the default of plans.json. */
    final class Plans
    {
        public static bool $open = true;

        /** @var array<string, mixed> */
        public static array $limits = [];

        public static function open(string $extension, mixed $server): bool
        {
            return self::$open;
        }

        public static function limit(string $extension, mixed $server, string $key): mixed
        {
            return self::$limits[$key] ?? ($key === 'copies' ? 0 : true);
        }
    }
}

namespace ZrzurBot {
    /** A stand-in for Zrzur Bot: it only writes down what it was told. */
    final class Hand
    {
        /** @var list<string> */
        public static array $told = [];

        /** @var list<?string> */
        public static array $links = [];

        public static function event(string $extension, string $kind, mixed $server, array $facts, ?string $url = null): bool
        {
            self::$told[] = "event $kind";
            self::$links[] = $url;

            return true;
        }

        public static function person(string $extension, mixed $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
        {
            self::$told[] = "person $kind";

            return true;
        }
    }
}

namespace {
    use Illuminate\Contracts\Http\Kernel;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Str;
    use Pterodactyl\Contracts\Servers\CreatesServers;
    use Pterodactyl\Contracts\Servers\DeletesServers;
    use Pterodactyl\Facades\Daemon;
    use Pterodactyl\Models\Allocation;
    use Pterodactyl\Models\Egg;
    use Pterodactyl\Models\EggVariable;
    use Pterodactyl\Models\Node;
    use Pterodactyl\Models\Server;
    use Pterodactyl\Models\Subuser;
    use Pterodactyl\Models\User;

    require '/app/vendor/autoload.php';
    require __DIR__.'/own.php';
    $app = require '/app/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $own = getenv('FACTORIOX') ?: null;
    // Without these a failure outside the tests' own catch ends with code 0, and a panel without a request cannot write the
    // link of the mail that making a subuser sends.
    set_exception_handler(function (Throwable $problem): void {
        echo $problem, "\n";
        exit(1);
    });
    $app->instance('request', Request::create((string) config('app.url')));
    Illuminate\Support\Facades\Notification::fake();
    $app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });

    // The panel's own worker runs the installed code: here nothing is handed to it, and $work does the jobs.
    // A cache of its own: what the pretended portal says must not reach the pages of others on this panel.
    config(['cache.default' => 'array', 'queue.default' => 'nothing', 'queue.connections.nothing' => ['driver' => 'null']]);
    // Every step of a change, here in this process, with the waiting between them cut short.
    $work = function (int $seconds = 300) use (&$server): ?Factorio\Change {
        for ($end = time() + $seconds; time() < $end; usleep(600_000)) {
            $change = Factorio\Change::query()->where('server_id', $server->id)->where('state', 'running')->first();
            if ($change === null) {
                break;
            }
            (new Factorio\Work($change->id))->handle();
        }

        return Factorio\Change::query()->where('server_id', $server->id)->latest('id')->first();
    };

    $wrong = $asked = 0;
    $is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
        $asked++;
        if ($want !== $got) {
            $wrong++;
            echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
        }
    };
    $last = null;
    $waits = 0;
    $ask = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel, &$last, &$server, &$ask, &$waits): int {
        $app->forgetScopedInstances();
        $request = Request::create("/api/client/servers/$server->uuid/extensions/factorio$path", $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body, JSON_PRESERVE_ZERO_FRACTION));
        $app->instance('request', $request);
        $app['auth']->forgetGuards();
        if ($user) {
            $app['auth']->guard('web')->setUser($user->fresh());
        }
        $last = $kernel->handle($request);
        // The limit of the panel stays as it is: we wait as long as it says.
        if ($last->getStatusCode() === 429 && $waits < 8) {
            $waits++;
            $pause = min(61, max(1, (int) $last->headers->get('Retry-After', '60')));
            echo "waited {$pause} s for the request limit ($path)\n";
            sleep($pause + 1);

            return $ask($user, $method, $path, $body);
        }
        if ($last->getStatusCode() >= 500) {
            echo "$path: ", substr((string) $last->getContent(), 0, 900), "\n";
        }

        return $last->getStatusCode();
    };
    $json = function (?string $key = null) use (&$last): mixed {
        return data_get(json_decode((string) $last->getContent(), true), $key);
    };
    $until = function (callable $good, int $seconds = 40): bool {
        for ($end = time() + $seconds; time() < $end; usleep(500_000)) {
            if ($good()) {
                return true;
            }
        }

        return false;
    };

    $clean = function (): void {
        foreach (Server::query()->where('name', 'Factorio test')->get() as $old) {
            app(DeletesServers::class)->withForce()->delete($old);
        }
        $egg = Egg::query()->where('name', 'Factorio test egg')->first();
        if ($egg !== null) {
            EggVariable::query()->where('egg_id', $egg->id)->delete();
            $egg->delete();
        }
        User::query()->where('username', 'like', 'factx-%')->delete();
        Allocation::query()->where('ip_alias', 'factx-test')->delete();
    };
    if (($argv[1] ?? '') === 'clean') {
        $clean();
        exit("Cleaned.\n");
    }
    $clean();

    $admin = User::query()->where('username', 'admin')->firstOrFail();
    $person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "factx-$name", 'email' => "factx-$name@example.test", 'name_first' => 'Factorio', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
    [$owner, $full, $some, $viewer, $stranger] = [$person('owner'), $person('full'), $person('some'), $person('viewer'), $person('stranger')];
    // The official egg, with the pretended program in its place.
    $official = json_decode((string) file_get_contents(__DIR__.'/egg.json'), true);
    $egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
    $egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => 'Factorio test egg', 'description' => 'A pretended server of the game.', 'docker_images' => ['Test' => '~byteprint-factorio-test:1'], 'startup' => $official['startup'],
        'script_install' => "#!/bin/bash\n", 'config_files' => $official['config']['files'], 'config_startup' => $official['config']['startup'], 'config_stop' => $official['config']['stop']])->save();
    foreach ($official['variables'] as $variable) {
        EggVariable::query()->forceCreate(['egg_id' => $egg->id] + array_diff_key($variable, ['field_type' => 1]));
    }
    // The panels here share one Docker: a port of its own for each, or the second server does not start.
    $spot = Allocation::query()->forceCreate(['node_id' => Server::query()->where('name', 'Survival')->value('node_id') ?? Node::query()->value('id'), 'ip' => '127.0.0.1', 'ip_alias' => 'factx-test', 'port' => 48660 + crc32((string) config('app.url')) % 200]);
    $server = app(CreatesServers::class)->create(['name' => 'Factorio test', 'description' => '', 'owner_id' => $owner->id, 'egg_id' => $egg->id, 'image' => '~byteprint-factorio-test:1', 'startup' => $egg->startup,
        'environment' => ['SAVE_NAME' => 'world'] + array_column($official['variables'], 'default_value', 'env_variable'), 'memory' => 256, 'swap' => 0, 'disk' => 500, 'io' => 500, 'cpu' => 100, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 0, 'allocation_id' => $spot->id]);
    $until(fn (): bool => $server->fresh()->status === null, 90);
    $server = $server->fresh();
    $is('installed', null, $server->status);
    $files = Daemon::server($server)->files();
    require __DIR__.'/made.php';
    foreach (['bin/x64', 'data/base/prototypes', 'data/space-age', 'mods', 'saves'] as $folder) {
        $files->createDirectory($folder, '/');
    }
    $program = (string) file_get_contents(__DIR__.'/game.py');
    $settings = json_encode(['_comment_name' => 'kept', 'name' => 'x', 'description' => 'x', 'tags' => ['game'], 'max_players' => 0, 'visibility' => ['public' => false, 'lan' => true], 'username' => '', 'password' => '', 'token' => '', 'game_password' => 'Old-Secret-1', 'require_user_verification' => true,
        'max_upload_in_kilobytes_per_second' => 0, 'allow_commands' => 'admins-only', 'autosave_interval' => 10, 'autosave_slots' => 5, 'afk_autokick_interval' => 0, 'auto_pause' => true, 'my_own_key' => ['deep' => 1.0]], JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION);
    $presets = implode(",\n", array_map(fn (string $name, int $at): string => "[\"$name\"] = {order = \"$at\", basic_settings = {autoplace_controls = {[\"coal\"] = {richness = \"very-good\"}}}, advanced_settings = {pollution = {ageing = 0.5}}}",
        ['default', 'rich-resources', 'marathon', 'death-world', 'death-world-marathon', 'rail-world', 'ribbon-world', 'lakes', 'island'], range(1, 9)));
    $controls = implode(",\n", array_map(fn (string $name): string => "{type = \"autoplace-control\", name = \"$name\", richness = true, order = \"a\", category = \"resource\"}", ['iron-ore', 'copper-ore', 'stone', 'coal', 'uranium-ore', 'crude-oil']))
        .",\n".implode(",\n", array_map(fn (string $name, string $kind): string => "{type = \"autoplace-control\", name = \"$name\", order = \"b\", category = \"$kind\"}", ['water', 'trees', 'rocks', 'starting_area_moisture', 'nauvis_cliff', 'enemy-base'], ['terrain', 'terrain', 'terrain', 'terrain', 'cliff', 'enemy']));
    foreach (['data/base/prototypes/map-gen-presets.lua' => "data:extend(\n{{type = \"map-gen-presets\", name = \"default\", $presets}})", 'data/base/prototypes/autoplace-controls.lua' => "data:extend({\n$controls})", 'bin/x64/factorio' => $program, 'data/base/info.json' => '{"name": "base", "version": "2.1.28"}', 'data/space-age/info.json' => '{"name": "space-age", "version": "2.1.28", "title": "Space Age", "dependencies": ["base"]}',
        'data/server-settings.json' => $settings, 'made.zip' => save()] as $name => $text) {
        $files->putContent("/$name", $text);
    }
    $state = fn (): string => (string) (json_decode((string) json_encode(Daemon::server($server)->details()), true)['state'] ?? '');
    $power = function (string $signal) use (&$server, $state, $until): void {
        // The node drops a signal that comes while the one before is still being carried out, which a busy computer makes long.
        for ($try = 0; $try < 4; $try++) {
            Daemon::server($server)->power($signal);
            if ($until(fn (): bool => $state() === ($signal === 'start' ? 'running' : 'offline'), 20)) {
                return;
            }
        }
    };
    $told = fn (): array => explode("\n", trim((string) rescue(fn () => $files->getContent('/told.txt'), '', false)));
    // Every right a helper can have here. "some" lacks only the panel's right for the values of the start.
    $all = ['startup.read', 'startup.update', 'control.console', 'control.start', 'control.stop', 'control.restart', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive', ...array_map(fn ($r) => "ext.factorio.$r", ['view', 'settings', 'map', 'saves', 'players', 'mods', 'version', 'restart'])];
    foreach ([[$full, $all], [$some, array_values(array_diff($all, ['startup.update']))], [$viewer, ['file.read', 'ext.factorio.view']]] as [$user, $rights]) {
        Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
    }
}
