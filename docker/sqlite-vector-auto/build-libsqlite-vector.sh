#!/bin/sh
# Archives sqlite-vector's translation units into build/libsqlite_vector.a,
# compiled by upstream's own rules (the release tree's Makefile) so that the
# PHP module links the same object code as upstream's vector.so:
#
#   -O3 -fPIC for every unit, and the AVX2 / AVX-512 instructions enabled
#   only for their two units. Their kernels are guarded by __AVX2__ /
#   __AVX512F__, so without those flags they compile to nothing and every
#   x86 build silently falls back to the scalar kernels; with them, the
#   baseline target of the other units is unchanged and the runtime probe in
#   init_distance_functions() still decides which set gets installed.
#
# The units are compiled as a loadable extension (no SQLITE_CORE): every
# SQLite call goes through the API table SQLite hands to the entry point, so
# the archive has no undefined SQLite symbol and the PHP module is the only
# one linked to the system libsqlite3.
#
# Usage: build-libsqlite-vector.sh /path/to/sqlite-vector-<version>
set -eu

SRC=$1

if [ ! -f "$SRC/src/sqlite-vector.c" ] || [ ! -f "$SRC/Makefile" ]; then
    echo "not a sqlite-vector release tree: $SRC" >&2
    exit 1
fi

# Every unit under src/, including ones a later version would add.
OBJECTS=$(cd "$SRC/src" && ls *.c | sed -e 's/\.c$/.o/' -e 's|^|build/|')

make -C "$SRC" $OBJECTS >/dev/null
ar rcs "$SRC/build/libsqlite_vector.a" "$SRC"/build/*.o

echo "libsqlite_vector.a: $(ar t "$SRC/build/libsqlite_vector.a" | tr '\n' ' ')"
