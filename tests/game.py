#!/usr/bin/env python3
"""Pretends to be the headless program of Factorio, as far as the extension speaks with it. How the real one answers was seen on 2.1.28, see docs/facts.md.
Saves are copies of /home/container/made.zip, which the test puts there. "told.txt" gets every command."""
import json, os, re, shutil, sys, time

args = sys.argv[1:]


def value(name, usual=None):
    return args[args.index(name) + 1] if name in args else usual


def fail(text):
    print(f'   0.500 Error Main.cpp:1000: {text}', flush=True)
    sys.exit(1)


def note(line):
    with open('told.txt', 'a', encoding='utf8') as file:
        file.write(line + '\n')


def new_enough(version):
    return tuple(map(int, json.load(open('data/base/info.json'))['version'].split('.'))) >= version


def make(path):
    os.makedirs(os.path.dirname(path) or '.', exist_ok=True)
    shutil.copyfile('made.zip', path)


if '--create' in args or '--generate-map-preview' in args:
    note('run ' + ' '.join(args))
    if os.path.exists('slow-program'):
        time.sleep(60)
    if '--exchange-string' in args and value('--exchange-string').startswith('>>>bad'):
        fail('Map exchange string is from a newer version.')
    if '--map-gen-settings' in args and os.path.exists(value('--map-gen-settings')):
        given = json.load(open(value('--map-gen-settings')))
        json.dump(given, open('given.json', 'w'))
    if '--create' in args:
        make(value('--create'))
        print('   1.000 Info Main.cpp:1: Creating new map', flush=True)
        if '--start-server' not in args:
            sys.exit(0)
    else:
        with open(value('--generate-map-preview'), 'wb') as file:
            file.write(b'\x89PNG\r\n\x1a\n' + b'picture of a map' * 50)
        print('coal: totalEntityCount=347, totalRichness=286053', flush=True)
        sys.exit(0)

path = value('--start-server')
settings = json.load(open(value('--server-settings')))
if not os.path.exists(path):
    fail(f'Couldn\'t read file "{path}": No such file or directory')
if os.path.exists('mods/broken_1.0.0.zip'):
    fail('Failed to load mods: broken')
lists = {name: json.load(open(f'server-{name}list.json')) if os.path.exists(f'server-{name}list.json') else [] for name in ('admin', 'ban', 'white')}
online = ['Mara', 'Tom.K']


def keep(name):
    with open(f'server-{name}list.json', 'w') as file:
        json.dump(lists[name], file)


note('start ' + ' '.join(args))
print('   0.100 Info Main.cpp:1: Factorio pretended', flush=True)
print(f'   1.200 Info ServerMultiplayerManager.cpp:700: Hosting game at IP ADDR:({{0.0.0.0:{value("--port")}}})', flush=True)
while True:
    line = sys.stdin.readline()
    if not line:
        break
    line = line.strip()
    if not line:
        continue
    note(line)
    word = line.split(' ')
    if word[0] == '/quit':
        if os.path.exists('slow-stop'):
            print('   9.000 Info Quitting: saving', flush=True)
            time.sleep(20)
        break
    if line == '/players online':
        print(f'Online players ({len(online)}):\n' + ''.join(f'  {name} (online)\n' for name in online), end='')
    elif line == '/time':
        print('1 day, 2 hours, 3 minutes and 4 seconds')
    elif line == '/evolution':
        print('[planet=nauvis] Nauvis - Evolution factor: 0.4512. (Time 12%) (Pollution 60%) (Spawner kills 27%)')
    elif line == '/server-save':
        print('Saving the map')
        if os.path.exists('no-save'):
            continue
        make(path)
        print('Saving finished')
    elif word[0] == '/kick':
        if word[1] in online:
            online.remove(word[1])
            print(f'2026-12-25 12:00:00 [KICK] {word[1]} was kicked by <server>. Reason: {" ".join(word[2:]) or "unspecified"}.')
        else:
            print(f"Player {word[1]} doesn't exist.")
    elif word[0] == '/promote':
        lists['admin'].append(word[1].lower())
        keep('admin')
        print(f'2026-12-25 12:00:00 [PROMOTE] {word[1]} was promoted to admin by <server>.')
    elif word[0] == '/demote':
        lists['admin'] = [name for name in lists['admin'] if name != word[1].lower()]
        keep('admin')
        print(f'2026-12-25 12:00:00 [DEMOTE] {word[1]} was demoted from admin by <server>.')
    elif word[0] == '/ban':
        lists['ban'].append({'username': word[1].lower(), 'reason': ' '.join(word[2:])})
        keep('ban')
        print(f'{word[1]} was added to the banlist.')
    elif word[0] == '/unban':
        lists['ban'] = [one for one in lists['ban'] if (one if isinstance(one, str) else one['username']) != word[1].lower()]
        keep('ban')
        print(f'2026-12-25 12:00:00 [UNBANNED] {word[1]} was unbanned by <server>.\nUnbanned {word[1]}.')
    elif word[0] == '/whitelist':
        print(f'The whitelist: {" ".join(word[1:])}.')
    elif word[:2] == ['/config', 'set']:
        # What the real one prints, as one line; a bad value brings what is expected.
        print('Server settings: changed.' if not line.endswith(' bad') else '<true/false> - whether')
    elif word[0] == '/shout':
        print(f'2026-12-25 12:00:00 [CHAT] <server>: {line[7:]}')
    elif not line.startswith('/'):
        print(f'2026-12-25 12:00:00 [CHAT] <server>: {line}')
    sys.stdout.flush()
print('   9.900 Info ServerMultiplayerManager.cpp:1: Goodbye', flush=True)
