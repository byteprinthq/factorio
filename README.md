# Factorio

Everything a Factorio server needs, on one page: settings as a form, new maps with a real preview, saves with a way back, players, mods, versions and planned restarts.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The overview of a Factorio server: players, save in use, age of the map and what needs attention](art/page.webp)

This is not an official tool. It has nothing to do with Wube Software, the makers of the game.

## What you get

A page "Factorio" on every server that runs the game:

- **Overview**: is it running, who is on, which save and how old the map is, how strong the enemies have become, which version, and in plain words what is wrong:
  a save of a newer version, a mod that is missing, settings that cannot be read, why the last start failed.
- **Settings**: `server-settings.json` as a form with a search and an explanation for each value. What the running game takes at once it takes at once; the page says what waits
  for the next start. Settings it does not know stay as they are, and passwords are never shown again.
- **New map**: the presets of the game, every value of the map, a seed or a map exchange string. The program of the server draws a picture of it before you decide.
- **Saves**: load, copy, save as, rename, upload, download, delete. A copy is made before anything is replaced.
- **Players**: who is on, kick, ban with a reason, administrators, who may join, a message to everybody.
- **Mods**: find them in the mod portal, install them with everything they need, update, switch, upload, or take exactly what a save was played with. Settings of mods as a form.
- **Version**: stable, experimental or an older one, compared with the checksum of factorio.com, with a way back.
- **Restarts**: by plan, once or every week, with warnings in the game. Also saves, copies and messages.

## Every feature in pictures

### See how things stand

Is it running, who is on, which map, and what needs attention.

![The overview of a Factorio server with players, save, age of the map and evolution of the enemies](art/page.webp)

### Change settings without opening a file

Every value has an explanation. The last change can be taken back.

![Settings of a Factorio server as a form with a search](art/settings.webp)

### Look at a map before you make it

A preset of the game or your own values, and the picture the game itself draws for them.

![Presets of the game beside the preview of a map](art/map.webp)

### Turn every knob

How often, how large and how rich each resource is, on every planet, and how the enemies grow.

![Values for resources, land and enemies of a new map](art/values.webp)

### Keep saves safe

Load, copy, rename, upload and download. What is deleted or replaced can be put back.

![Saves of a server with their version and copies below](art/saves.webp)

### Look after players

Administrators, bans and who may join, also while the server is off.

![Lists of administrators, banned players and who may join](art/players.webp)

### Find and install mods

With what they need, and only what fits the version of your server.

![Mods from the portal for a word that was searched](art/find.webp)

### The mods your save needs

A save remembers its mods. The page compares them with the server and brings the right ones.

![What the save was played with, and the installed mods below](art/mods.webp)

### Know what comes along

Before a mod is installed, you see every file that comes with it.

![Dialog with the files a mod needs](art/install.webp)

### Change the version, with a way back

The save is copied first, and the version before can be put back.

![The version on the server, the stable and the experimental one](art/version.webp)

### Plan restarts

Once or on chosen days, with warnings in the game.

![Dialog for a planned restart with days, time and a message](art/restarts.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The same overview in Arabic, laid out from right to left"> <img src="art/phone.webp" width="26%" alt="The overview on a phone">

## Install

    byp install https://github.com/byteprinthq/factorio

You need Pterodactyl v2 and [byp](https://github.com/byteprinthq/byteprint). Without byp: take the `.byp` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions. The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the word in its menu from the package.

## Settings (admin)

| Setting | Default | |
|---|---|---|
| Eggs of the game | empty | Empty: recognised by the start command. |
| Safety copies kept | 20 | Copies the extension made by itself, per server. Copies made by hand and deleted saves are never cleared away. |

## Rights of subusers

`view`, `settings`, `map`, `saves`, `players`, `mods`, `version`, `restart`. On top of these the panel's own rights count: reading files to see, creating and
updating files to change, deleting files to remove, the console for commands, starting and stopping to draw or make a map, restart for restarts.
Which save is loaded and some settings stand in startup values, so changing them also needs the panel's right to change the startup. The page says so when it is missing.

Whoever has `mods` can put programs into the game, and use the account for the mod portal that is kept for this server, without seeing its token.

## What leaves the panel

- `factorio.com` and `updater.factorio.com`: which versions there are, at most every six hours, and the program itself when you change the version.
- `mods.factorio.com`: the list of mods once a day and only when somebody searches, the pages of the mods you look at or have, and the files you install.
- The name and token for the mod portal go only to `mods.factorio.com`, from the panel. The node gets an address that is good for a short time, never the token.

Without a Factorio server nothing is asked.

## Through Zrzur

With the extension Zrzur Bot installed: a restart is coming, a planned restart did not happen. Without it nothing changes.

## With other extensions

- **Plans**: limits for copies made by hand, for changing the version and for adding mods. Where the extension is closed for a server, its addresses refuse and what is planned waits.
- **Planner**: what is planned here stands in its calendar.
- While this extension changes the program, the mods or a map, others cannot start the server, and it waits while they work.
  A schedule of the panel with a power action goes past this: plan none for the minutes such a change takes.

## Limits, said openly

- **Not tried with a real account.** The mod portal gives files only to accounts that own the game, so no mod was ever downloaded from it here. Finding mods, what they need and refusing a wrong key were tried with the real portal; the
  download with a valid key was tried against a stand-in that answers as described in the wiki. The same goes for standing in the public list.
- **Not tried with a real player**, for the same reason. The game's answers with nobody in it are read; the names of people were tried with a pretended server.
- Drawing a preview and making a map need the server to be off. The node cannot run a second program beside the game.
- The map exchange string can be used from version 2.1.7 of the server on. The one of a running map cannot be shown: the game gives it only to a Lua command, and that ends achievements in the save.
- Settings of a map that exists cannot be changed here. The game does that only with Lua commands.
- Mods can only be changed while the server is off. The game reads them when it starts.
- Settings of mods appear once the game has written `mod-settings.dat`. They carry the names the mods gave them, without explanations, because those stand inside the mods.
- A new mod can end the start, for example when two mods do not agree although they do not say so. The overview then shows what the game said, and one press puts the mods back as they were.
- Changing the version needs about 700 MB of free disk for a moment, and the version before stays until the next change (about 300 MB).
- Versions before 1.1 are not offered, and some old ones that factorio.com lists can no longer be downloaded there. The page says so before it changes anything.
- Taking back a change of the mods puts the folder as it was before that change. Mod files uploaded since then are deleted with it, and only the last change can be taken back.
- Schedules of the panel and its power actions for many servers at once do not know that a change of the version is running. It then stops cleanly, and you can go on with it afterwards.
- When the disk fills up while files are being fetched, the page says that they were not fetched. It does not say that the disk is the reason.
- **Also not tried:** a node that goes away in the middle of a change, and ARM machines, although their egg is recognised.
- Clusterio is something else and is not looked after here.
- Restart warnings are given at 30, 15, 10, 5 and 1 minutes, on a clock that ticks once a minute.

What was seen on real servers, with the versions it was tried with: [docs/facts.md](docs/facts.md).

## Remove it

    byp remove factorio

`byp off factorio` only pauses it: the page and its addresses are gone, planned restarts do not run, everything is kept until `byp on factorio`.

Removing also clears its three tables in the panel's database: what is planned, the list of past changes, and the accounts for the mod portal. If you switched it off first, they stay
for the next time you install it. Saves, mods and what was set in the game are not touched.

**What stays in the server's folder**, all of it in `.factorio` (delete the folder in the file manager when you do not need it; until then it counts towards the disk space):

| In `.factorio` | What it is |
|---|---|
| `saves` | copies of saves and deleted saves |
| `history` | what settings were before a change |
| `pictures` | the last six previews |
| `before-<number>` | the version, or the mods, from before the last change |
| `arrivals`, `coming`, `new`, `new-mods`, `job` | files on the way in, and work under way |

## Build it yourself

    byp dev

Tests: `tests/run.sh <panel>` runs `units.php` for reading and writing and `panel.php` for every route on a real panel and node with a pretended program of the game.

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

Factorio is a trademark of Wube Software, used here only to say what this is for.

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
