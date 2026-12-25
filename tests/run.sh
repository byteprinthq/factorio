#!/usr/bin/env bash
# tests/run.sh <panel> (byteprint-live2, byteprint-all ...) [own]: every test. The extension of this folder has to be installed there.
# "own" as the second word: the code of this folder is tested inside the test processes, not the installed one.
# It makes a server, an egg and people of its own with a pretended game, and takes only those away again.
# The image of the pretended game stays: a server made for trying out may use it.
cd "$(dirname "$0")/.." || exit 2
export MSYS_NO_PATHCONV=1
[ -n "$1" ] || { echo "usage: tests/run.sh <panel> [own]"; exit 2; }
own=""; [ "$2" = own ] && own="-e FACTORIOX=/tmp/factx"
box=$1-panel-1 image=byteprint-factorio-test:1 bad=0

want=$(sed -n 's/.*"version": *"\([^"]*\)".*/\1/p' extension.json | head -1)
have=$(docker exec "$box" sed -n 's/.*"version": *"\([^"]*\)".*/\1/p' /app/extensions/factorio/extension.json 2>/dev/null | head -1)
[ -n "$own" ] || [ "$want" = "$have" ] || { echo "panel: did not run, $1 has version '${have:-none}' installed and this folder is $want"; exit 1; }
docker image inspect "$image" >/dev/null 2>&1 || docker build -q -t "$image" tests >/dev/null || { echo "panel: did not run, the image of the pretended server was not built"; exit 1; }
docker exec "$box" sh -c 'rm -rf /tmp/factx; mkdir -p /tmp/factx' && tar -cf - tests php routes plans.json database resources | docker exec -i "$box" tar -C /tmp/factx -xf - || { echo "panel: did not run, the files could not be copied"; exit 1; }

# The archive of "another version" that factorio.com would give out.
docker run --rm "$image" cat /opt/program.tar.xz | docker exec -i "$box" sh -c 'cat > /tmp/factx/tests/program.tar.xz' || { echo "panel: did not run, there is no archive"; exit 1; }

part() {
    out=$(docker exec -u nginx $own "$box" timeout "$2" php "/tmp/factx/tests/$1.php" 2>&1)
    code=$?
    last=$(printf '%s\n' "$out" | tail -1)
    count=$(printf '%s' "$last" | sed -n -e 's/^\([0-9]*\) asked, 0 wrong$/\1/p' -e 's/^All \([0-9]*\) right\.$/\1/p')
    if [ "$code" = 0 ] && [ -n "$count" ]; then
        printf '%s\n' "$out" | grep -E '^(waited |memory:|request for|killed after|rest of the move|put back:)' | sed 's/^/  /'
        echo "$1: $count right"
    else
        printf '%s\n' "$out" | grep -v '^#' | head -80 | cut -c1-600
        echo "$1: FAILED (code $code)"
        bad=1
    fi
}
if ! command -v node >/dev/null; then echo "page: did not run, there is no node here"; else
out=$(timeout 60 node tests/here.mjs 2>&1); code=$?
count=$(printf '%s\n' "$out" | tail -1 | sed -n 's/^\([0-9]*\) asked, 0 wrong$/\1/p')
if [ "$code" = 0 ] && [ -n "$count" ]; then echo "page: $count right"; else printf '%s\n' "$out" | tail -25; echo "page: FAILED (code $code)"; bad=1; fi
fi
part units 300
part panel 2700

docker exec -u nginx $own "$box" timeout 300 php /tmp/factx/tests/panel.php clean >/dev/null || { echo "clean: FAILED"; bad=1; }
docker exec "$box" rm -rf /tmp/factx
exit $bad
