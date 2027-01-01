/*
   +----------------------------------------------------------------------+
   | sqlite_vector_auto                                                    |
   +----------------------------------------------------------------------+
   | Pre-registers sqlite-vector on every SQLite connection of the        |
   | process, from the module startup hook, so Pdo\Sqlite connections     |
   | get the vector engine without loadExtension().                        |
   |                                                                      |
   | Under ZTS, php-src refuses Pdo\Sqlite::loadExtension() and           |
   | SQLite3::loadExtension() to every SAPI but cli, cgi and embed        |
   | (ext/pdo_sqlite/pdo_sqlite.c), which is every FrankenPHP worker.     |
   | SQLite has its own entry for the same job: sqlite3_auto_extension()  |
   | runs a registered entry point on every database opened in the        |
   | process, whichever SAPI, thread or extension opens it — and before   |
   | any statement runs on it. Module startup (MINIT) runs once per       |
   | process, before any request thread exists.                           |
   |                                                                      |
   | The module exposes no PHP function: loading it is the whole effect.  |
   +----------------------------------------------------------------------+
 */

#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "php.h"
#include "ext/standard/info.h"

#include <sqlite3.h>
#include <stdio.h>
#include <unistd.h>

/* sqlite-vector's entry point (src/sqlite-vector.h). Declared here instead
 * of included: that header pulls sqlite3ext.h, which rewrites every
 * sqlite3_* call into a lookup through the extension-API table. Right for
 * the engine's own translation units, wrong for this one, which calls
 * sqlite3_auto_extension() directly on the system library.
 *
 * SQLite calls it exactly as sqlite3_load_extension() would — with the
 * database, an error-message slot and the API table — because it is the
 * same contract: the engine compiled as a loadable extension cannot tell
 * the two apart. */
int sqlite3_vector_init(sqlite3 *db, char **pzErrMsg, const sqlite3_api_routines *pApi);

/* Process-wide on purpose: the auto-extension list it mirrors lives in the
 * SQLite library, one instance per process whatever the thread count. A
 * second module startup in the same process must not register the entry
 * point twice, which would initialise every new database connection twice. */
static int sqlite_vector_auto_registered = 0;

/* Diagnostics for the image's startup logs, off unless asked for: one line
 * per process started, which is how "registered once per process" is
 * observed rather than assumed. SQLITE_VECTOR_AUTO_DEBUG=1 enables it. */
static void sqlite_vector_auto_trace(const char *event)
{
	const char *debug = getenv("SQLITE_VECTOR_AUTO_DEBUG");

	if (debug == NULL || *debug == '\0') {
		return;
	}
	fprintf(stderr, "[sqlite_vector_auto] %s: sqlite-vector %s, SQLite %s, pid %d\n",
		event, SQLITE_VECTOR_AUTO_ENGINE_VERSION, sqlite3_libversion(), (int) getpid());
}

PHP_MINIT_FUNCTION(sqlite_vector_auto)
{
	if (!sqlite_vector_auto_registered) {
		/* The cast is required: SQLite takes a generic void (*)(void) and
		 * calls entry points with up to three arguments. */
		int result = sqlite3_auto_extension((void (*)(void)) sqlite3_vector_init);

		if (result != SQLITE_OK) {
			zend_error(E_CORE_ERROR, "sqlite_vector_auto: sqlite3_auto_extension() failed: %s (SQLite %s)",
				sqlite3_errstr(result), sqlite3_libversion());
			return FAILURE;
		}
		sqlite_vector_auto_registered = 1;
	}
	sqlite_vector_auto_trace("module startup: sqlite-vector registered for every SQLite connection");
	return SUCCESS;
}

PHP_MSHUTDOWN_FUNCTION(sqlite_vector_auto)
{
	if (sqlite_vector_auto_registered) {
		sqlite3_cancel_auto_extension((void (*)(void)) sqlite3_vector_init);
		sqlite_vector_auto_registered = 0;
	}
	/* No sqlite3_shutdown() here: PHP's own SQLite extensions do not call it
	 * at shutdown either, and the library is not this module's to close. */
	return SUCCESS;
}

PHP_MINFO_FUNCTION(sqlite_vector_auto)
{
	php_info_print_table_start();
	php_info_print_table_header(2, "sqlite_vector_auto support", "enabled");
	php_info_print_table_row(2, "sqlite-vector (registered at module startup)", SQLITE_VECTOR_AUTO_ENGINE_VERSION);
	php_info_print_table_row(2, "SQLite library", (char *) sqlite3_libversion());
	php_info_print_table_end();
}

zend_module_entry sqlite_vector_auto_module_entry = {
	STANDARD_MODULE_HEADER,
	"sqlite_vector_auto",
	NULL,                               /* no PHP function: loading it is the whole effect */
	PHP_MINIT(sqlite_vector_auto),
	PHP_MSHUTDOWN(sqlite_vector_auto),
	NULL,                               /* RINIT */
	NULL,                               /* RSHUTDOWN */
	PHP_MINFO(sqlite_vector_auto),
	"0.1.0",
	STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_SQLITE_VECTOR_AUTO
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(sqlite_vector_auto)
#endif
