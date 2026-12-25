<?php

declare(strict_types=1);

use Factorio\MapController;
use Factorio\ModsController;
use Factorio\OverviewController;
use Factorio\PlayersController;
use Factorio\SavesController;
use Factorio\SettingsController;
use Factorio\VersionController;
use Illuminate\Support\Facades\Route;

// /api/client/servers/{server}/extensions/factorio. The panel lets every person of a server through: each action checks its own rights.
// The word behind each limit gives it a counter of its own. Without it the panel counts everything a person does in one, and looking would use up changing.
Route::get('/here', [OverviewController::class, 'here']);
Route::get('/overview', [OverviewController::class, 'overview']);
Route::get('/now', [OverviewController::class, 'now']);
Route::get('/newest', [OverviewController::class, 'newest']);
Route::get('/online', [OverviewController::class, 'online'])->middleware('throttle:40,1,factorio-online');
Route::get('/world', [OverviewController::class, 'world'])->middleware('throttle:20,1,factorio-world');
Route::post('/save', [OverviewController::class, 'save'])->middleware('throttle:10,1,factorio-save');
Route::post('/say', [OverviewController::class, 'say'])->middleware('throttle:20,1,factorio-say');
Route::post('/resume', [OverviewController::class, 'resume'])->middleware('throttle:10,1,factorio-resume');
Route::get('/plans', [OverviewController::class, 'plans']);
Route::post('/plans', [OverviewController::class, 'plan'])->middleware('throttle:20,1,factorio-plan');
Route::delete('/plans/{id}', [OverviewController::class, 'calm'])->middleware('throttle:20,1,factorio-plan');

Route::get('/settings', [SettingsController::class, 'show']);
Route::put('/settings', [SettingsController::class, 'save'])->middleware('throttle:30,1,factorio-settings');
Route::post('/settings/undo', [SettingsController::class, 'undo'])->middleware('throttle:30,1,factorio-settings');

Route::get('/map', [MapController::class, 'index']);
Route::get('/map/now', [MapController::class, 'now']);
Route::get('/map/pictures/{id}', [MapController::class, 'picture']);
Route::post('/map/preview', [MapController::class, 'preview'])->middleware('throttle:10,1,factorio-map');
Route::post('/map', [MapController::class, 'make'])->middleware('throttle:10,1,factorio-map');

Route::get('/saves', [SavesController::class, 'index']);
Route::post('/saves/choose', [SavesController::class, 'choose'])->middleware('throttle:20,1,factorio-saves');
Route::post('/saves/keep', [SavesController::class, 'keep'])->middleware('throttle:20,1,factorio-saves');
Route::post('/saves/double', [SavesController::class, 'double'])->middleware('throttle:20,1,factorio-saves');
Route::post('/saves/rename', [SavesController::class, 'rename'])->middleware('throttle:20,1,factorio-saves');
Route::post('/saves/away', [SavesController::class, 'away'])->middleware('throttle:20,1,factorio-saves');
Route::post('/saves/upload', [SavesController::class, 'upload'])->middleware('throttle:20,1,factorio-upload');
Route::post('/saves/take', [SavesController::class, 'take'])->middleware('throttle:20,1,factorio-upload');
Route::post('/saves/link', [SavesController::class, 'link'])->middleware('throttle:20,1,factorio-link');
Route::post('/copies/{copy}/back', [SavesController::class, 'back'])->middleware('throttle:20,1,factorio-saves');
Route::delete('/copies/{copy}', [SavesController::class, 'forget'])->middleware('throttle:30,1,factorio-copies');

Route::get('/players', [PlayersController::class, 'index']);
Route::post('/players', [PlayersController::class, 'set'])->middleware('throttle:40,1,factorio-players');
Route::post('/players/kick', [PlayersController::class, 'kick'])->middleware('throttle:40,1,factorio-players');
Route::post('/players/whitelist', [PlayersController::class, 'whitelist'])->middleware('throttle:10,1,factorio-whitelist');

Route::get('/mods', [ModsController::class, 'index']);
Route::get('/mods/search', [ModsController::class, 'search'])->middleware('throttle:60,1,factorio-search');
Route::get('/mods/one', [ModsController::class, 'mod'])->middleware('throttle:60,1,factorio-search');
Route::get('/mods/updates', [ModsController::class, 'updates'])->middleware('throttle:20,1,factorio-updates');
Route::post('/mods/plan', [ModsController::class, 'plan'])->middleware('throttle:30,1,factorio-wish');
Route::post('/mods/get', [ModsController::class, 'get'])->middleware('throttle:20,1,factorio-mods');
Route::post('/mods/drop', [ModsController::class, 'drop'])->middleware('throttle:20,1,factorio-mods');
Route::post('/mods/back', [ModsController::class, 'back'])->middleware('throttle:20,1,factorio-mods');
Route::post('/mods/turn', [ModsController::class, 'turn'])->middleware('throttle:40,1,factorio-turn');
Route::post('/mods/upload', [ModsController::class, 'upload'])->middleware('throttle:20,1,factorio-upload');
Route::post('/mods/take', [ModsController::class, 'take'])->middleware('throttle:20,1,factorio-upload');
// Every try asks the portal whether a key is good: few enough that nobody finds one here.
Route::post('/mods/key', [ModsController::class, 'key'])->middleware('throttle:5,1,factorio-key');
Route::delete('/mods/key', [ModsController::class, 'forget']);
Route::put('/mods/settings', [ModsController::class, 'configure'])->middleware('throttle:20,1,factorio-mod-settings');
Route::post('/mods/settings/undo', [ModsController::class, 'unconfigure'])->middleware('throttle:20,1,factorio-mod-settings');

Route::get('/version', [VersionController::class, 'index']);
Route::post('/version', [VersionController::class, 'change'])->middleware('throttle:6,1,factorio-version');
Route::post('/version/back', [VersionController::class, 'back'])->middleware('throttle:6,1,factorio-version');
