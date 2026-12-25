# What the real server does

Seen on 25 December 2026 with the headless server from factorio.com, in containers of Wings with the official egg of Pterodactyl and beside it. Nothing here is from
memory; what was not seen says so. No account of the game was used.

| Version | What was tried |
|---|---|
| 2.1.28 (stable and experimental on this day) | everything below |
| 2.0.76 | change to it and back, saves, its presets, its example files, `--help` |
| 1.1.110 | change to it and back, a preview and a new map with its presets, the console, saves, `--help` |

## Where it comes from

| Address | What it says |
|---|---|
| `https://factorio.com/api/latest-releases` | the newest stable and experimental version; `headless` is the server |
| `https://updater.factorio.com/get-available-versions` | every version in steps from one to the next, under `core-linux_headless64`. Some of them (2.1.6, 2.0.77) can no longer be downloaded |
| `https://factorio.com/download/sha256sums/` | a checksum for each archive; the one of 2.1.28 fitted |
| `https://factorio.com/get-download/<version>/headless/linux64` | leads on to `dl.factorio.com`, without an account. 63 MB for 2.1.28, 57 MB for 2.0.76 and 1.1.110; 298 MB unpacked |
| `https://mods.factorio.com/api/mods` and `/api/mods/<name>/full` | open to everybody ([described in the wiki](https://wiki.factorio.com/Mod_portal_API)). The list leaves out what a mod needs, the page of one mod names it |
| `https://mods.factorio.com/download/...` | only with name and token of an account that owns the game; without, it leads to the sign-in page |
| `https://mods.factorio.com/api/bookmarks` | answers 403 to a name and token that do not belong together. This is how a key is checked before it is kept |

The archive has one folder `factorio/`, about 5,500 files and no links.

## The official egg

It makes the save when there is none and then starts it, and it writes eight values into `data/server-settings.json` at every start: name, description, most players, user name, token,
time between autosaves, number of autosaves, time until idle players are kicked. A change of these in the file is gone after the next start, so they are changed in the
variables. The number of players is open only to the administrator. There is no RCON in it; the console does the same work.

The egg with updates of mods keeps its save in the root and makes none by itself. The egg for ARM starts the same program through `box64` (not tried, there is no such machine here).
Clusterio looks after servers of its own and is something else.

The server is ready with the line `Hosting game at`, and `/quit` ends it with a save. It asks factorio.com for permission to start only when it shall be public or check accounts.

## Settings while it runs

`/config set <name> <value>` takes most settings at once. The answer is a sentence ("Autosave interval is now ..."), and for a wrong value a line with what is expected.
A password would stand in the console, so this page writes it only into the file. The game does not read the file again before the next start.

## Maps

- The headless program draws pictures: `--generate-map-preview`, without a screen, in 12 to 20 seconds for 512 to 1024 tiles. Five presets with seed 777 drawn by this extension were
  the same, byte for byte, as the pictures the program draws with its own `--preset`. Vulcanus worked as well.
- `--report-quantities` counts the resources in the picture.
- `--create` writes over a save with the same name without asking. The extension makes maps in a folder of its own.
- `--exchange-string` is there from 2.1.7 on. A string from a newer version is refused with a reason. The program cannot give the string of a save;
  only a Lua command in the running game can, and that ends achievements in this save, so it is not used.
- One program at a time: a second one in the same folder ends at the lock. The node can only start a server, not a second program beside it, so pictures and maps are made while the server is off.
- The presets stand in `data/base/prototypes/map-gen-presets.lua` as a small Lua table that is read without running it. 2.1.28: default, rich resources, marathon, death world,
  death world marathon, rail world, ribbon world, lakes, island.

- A resource a version does not know ("water" is one since 2.0) in `map-gen-settings.json` ends the program: `"water" is not a valid autoplace control name.` So names
  the version on the server does not list are left out when it draws or makes a map. The file of the person stays as it is.

## Saves

A zip that the game writes as a stream, so sizes stand behind each file. `level-init.dat` is the map on its first day and never changes. `level.dat0` (zlib) begins with the same head and
has the state of the last save. The head holds version, scenario, flags and the list of mods with their versions. Checked against saves of 1.1.110, 2.0.76 and 2.1.28.

A save of a newer version is refused: "Map version ... is higher than the game version". Autosaves are `saves/_autosave1.zip` and on. `/server-save` answers "Saving the map" and "Saving finished".

## Players

`/players online`, `/kick`, `/ban`, `/unban`, `/promote`, `/demote`, `/whitelist add`, `remove`, `enable`, `disable`. The lists are `server-adminlist.json`, `server-banlist.json` and
`server-whitelist.json` in the root, with names in small letters. The game reads them only when it starts and writes them itself while it runs. It asks the white list only when it is started
with `--use-server-whitelist`. Nobody was ever in a game here: that needs an account. So the names in "/players online" were read in the shape the game gives with nobody in it, and
"kick" was seen only with "Player ... doesn't exist".

`/time` answers with nothing on a map that is brand new. `/evolution` gives one line for each planet.

## Mods

- `mods/mod-list.json` says what is on. It is not written while the game runs. A mod that is not in it is on.
- A mod that is missing, for another line of versions, or with a dependency written wrongly ends the start. A damaged archive is left out. Of two versions the newest counts.
- `2.1` in `factorio_version` means every 2.1.x and nothing else.
- Elevated rails, quality, recycler and Space Age come with the server and are switched in the same list. Without the expansion a player cannot join while they are on (said by the makers, not tried).
- `mod-settings.dat` is a tree of values behind a version. Reading and writing it gives the same bytes. Settings "for the start" count for every save, the others only for new maps or new players.

## By plan

On the real server: a save after one minute, a copy after one minute and a restart after two with warnings, done by the scheduler and the queue of the panel. The minute costs two
questions to the database, 5 ms on a busy machine, and nothing else as long as nothing is planned or under way.

## Not tried

- Downloading a mod and standing in the public list with a real account
- A real player in the game
- An ARM machine
