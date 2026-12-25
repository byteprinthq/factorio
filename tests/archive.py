"""Packs the pretended program the way factorio.com packs the real one: another version, larger than a megabyte, with settings of its own in "data"."""
import io, json, os, sys, tarfile

program = open(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'game.py'), 'rb').read()
files = {'bin/x64/factorio': program + b'\n#' + os.urandom(1_300_000).hex().encode(), 'data/base/info.json': json.dumps({'name': 'base', 'version': '2.0.76'}).encode(), 'data/core/info.json': b'{"name": "core"}',
         'data/server-settings.example.json': b'{"name": "Example"}', 'data/changelog.txt': b'new', 'config-path.cfg': b'config-path=__PATH__executable__/../../config\n'}
with tarfile.open(sys.argv[1], 'w:xz') as tar:
    for name, text in files.items():
        entry = tarfile.TarInfo('factorio/' + name)
        entry.size, entry.mode = len(text), 0o755 if 'bin/' in name else 0o644
        tar.addfile(entry, io.BytesIO(text))
