<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class FactorioProvider extends ExtensionProvider
{
    public const array RIGHTS = ['view', 'settings', 'map', 'saves', 'players', 'mods', 'version', 'restart'];

    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-factorio::settings.$key");
        $this->registerPermissions($say('rights'), array_combine(self::RIGHTS, array_map(fn (string $right): string => $say("right_$right"), self::RIGHTS)));
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('eggs', 'eggs', [])->list(['max:191'], 100)->label($say('eggs'))->help($say('eggs_help')),
            Setting::make('copies', 'copies', 20, ['integer', 'between:1,500'])->field('number')->label($say('copies'))->help($say('copies_help')),
        ]));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The menu of every server asks this: it goes along with the panel's own answer.
        Along::with($this->id(), fn (User $user, Server $server): array => ['fits' => $user->can('ext.factorio.view', $server) && Place::fits($server)]);
        $this->wrapAction(SendsServerPower::class, fn (object $inner): object => new HoldsPower($inner));
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->call(Watch::tick(...))->everyMinute()->name('factorio:watch')->withoutOverlapping(5);
        });
        Planned::show(static function (object $entries): void {
            $rows = Plan::query()->whereBetween('at', [$entries->from(), $entries->to() - 1])->when($entries->servers() !== null, fn ($query) => $query->whereIn('server_id', $entries->servers()))->limit(5000)->get();
            foreach ($rows as $row) {
                // What comes again is shown each time it comes within the days that are looked at.
                for ($at = (int) $row->at, $n = 0; $at < $entries->to() && $n < 60; $n++) {
                    $entries->add('factorio', "plan-$row->id", $row->server_id, (string) trans("ext-factorio::ui.plan.what_$row->what"), $at, minutes: $row->what === 'restart' ? 5 : 1,
                        does: ['restart' => 'restart', 'save' => 'command', 'copy' => 'backup', 'message' => 'message'][$row->what], right: 'ext.factorio.view', page: 'factorio');
                    if ($row->clock === null) {
                        break;
                    }
                    $at = Plan::next($row->clock, $row->days ?: '1234567', $row->zone ?: 'UTC', $at);
                }
            }
        });
        // No key to the table of the servers: that would lock it while ours are made. What belonged to a server goes with it.
        Server::deleted(static function (Server $server): void {
            rescue(function () use ($server): void {
                foreach (['plans', 'changes', 'accounts'] as $table) {
                    DB::table("factorio_$table")->where('server_id', $server->id)->delete();
                }
            }, report: false);
        });
        // The panel deletes our files before it says "removed": what clears up must need none of our classes.
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier !== 'factorio') {
                return;
            }
            foreach (['plans', 'changes', 'accounts'] as $table) {
                Schema::dropIfExists("factorio_$table");
            }
            DB::table('migrations')->where('migration', '2026_12_25_120000_create_factorio_tables')->delete();
        });
    }
}
