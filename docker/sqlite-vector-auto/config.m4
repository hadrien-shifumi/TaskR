dnl config.m4 for sqlite_vector_auto
dnl
dnl Builds the PHP module that pre-registers sqlite-vector on every SQLite
dnl connection of the process (sqlite3_auto_extension at module startup), so
dnl Pdo\Sqlite connections get the vector engine without loadExtension() —
dnl which php-src refuses under ZTS for every SAPI but cli, cgi and embed,
dnl FrankenPHP's workers included.
dnl
dnl --with-sqlite-vector-src=DIR points at an extracted sqlite-vector release
dnl tree holding build/libsqlite_vector.a, the engine archived from
dnl upstream's own object rules (build-libsqlite-vector.sh does both).

PHP_ARG_WITH([sqlite-vector-src],
  [path to the extracted sqlite-vector sources, builds the sqlite_vector_auto extension],
  [--with-sqlite-vector-src=DIR])

if test "$PHP_SQLITE_VECTOR_SRC" = "no"; then
  AC_MSG_ERROR([sqlite_vector_auto needs --with-sqlite-vector-src=DIR, an extracted sqlite-vector release tree])
fi

if test -n "$PHP_SQLITE_VECTOR_SRC"; then
  if test ! -f "$PHP_SQLITE_VECTOR_SRC/build/libsqlite_vector.a"; then
    AC_MSG_ERROR([$PHP_SQLITE_VECTOR_SRC/build/libsqlite_vector.a not found: run build-libsqlite-vector.sh on the extracted sources first])
  fi

  dnl The engine's header, and the SQLite headers its release archive ships
  dnl (libs/sqlite3.h): the image has no libsqlite3-dev, and none is needed —
  dnl the extension-API table they declare contains, at the same offsets,
  dnl every routine sqlite-vector uses on the system library.
  PHP_ADD_INCLUDE([$PHP_SQLITE_VECTOR_SRC/src])
  PHP_ADD_INCLUDE([$PHP_SQLITE_VECTOR_SRC/libs])

  dnl The engine goes in as a static archive, handed to the linker itself
  dnl (-Wl,) so that libtool does not warn about a plain .a on its command
  dnl line. The module also links the system libsqlite3 by file name: the
  dnl image carries no libsqlite3.so symlink (that is the -dev package),
  dnl and libsqlite3.so.0 is the soname libphp.so loads too, so both resolve
  dnl to one library instance per process — and one auto-extension list.
  dnl Neither gets -L/-l, so no runpath to a build-only directory is recorded.
  SQLITE_VECTOR_AUTO_SHARED_LIBADD="-Wl,[$PHP_SQLITE_VECTOR_SRC]/build/libsqlite_vector.a -l:libsqlite3.so.0"
  PHP_SUBST([SQLITE_VECTOR_AUTO_SHARED_LIBADD])

  dnl The engine version comes from the pinned sources (as upstream's own
  dnl `make version` reads it) and is reported by php --ri. awk rather than
  dnl sed: the regexp's brackets and the # of the define are m4 syntax here.
  SQLITE_VECTOR_VERSION=`awk '/SQLITE_VECTOR_VERSION/ { gsub(/"/, "", $3); print $3 }' "$PHP_SQLITE_VECTOR_SRC/src/sqlite-vector.h"`
  if test -z "$SQLITE_VECTOR_VERSION"; then
    AC_MSG_ERROR([no SQLITE_VECTOR_VERSION in $PHP_SQLITE_VECTOR_SRC/src/sqlite-vector.h])
  fi
  AC_DEFINE_UNQUOTED([SQLITE_VECTOR_AUTO_ENGINE_VERSION], ["$SQLITE_VECTOR_VERSION"],
    [The sqlite-vector version compiled into the module])

  PHP_NEW_EXTENSION([sqlite_vector_auto], [sqlite_vector_auto.c], [$ext_shared])
fi
