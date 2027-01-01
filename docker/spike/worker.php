<?php

use Pdo\Sqlite;

/*
|----------------------------------------------------------------------
| Spike T0 — probe served by a real FrankenPHP worker (docker/spike/Caddyfile).
|----------------------------------------------------------------------
| Answers, as plain text, what a Pdo\Sqlite connection gets in a worker
| thread: the SAPI name, the SQLite and sqlite-vector versions, whether the
| manual extension load is still refused, and a nearest-neighbour search run
| without any loadExtension(). The vector engine is expected from the
| sqlite_vector_auto PHP module alone.
|
| $requests is a by-reference capture of a file-scoped variable, kept
| between requests by the loop below: FrankenPHP keeps a worker script in
| memory only while it keeps calling frankenphp_handle_request() — one call
| handles one request — so a counter that grows proves the same worker thread
| handled several requests. Without the loop, the thread re-runs the script
| from scratch for every request and every variable starts at zero again.
*/

$requests = 0;

$handler = static function () use (&$requests): void {
    $requests++;

    $pdo = new Sqlite('sqlite::memory:');

    $lines = [
        'sapi='.PHP_SAPI,
        'pid='.getmypid(),
        'requests_handled_by_this_thread='.$requests,
        'extension_loaded='.(extension_loaded('sqlite_vector_auto') ? 'true' : 'false'),
        'sqlite_version='.$pdo->query('SELECT sqlite_version()')->fetchColumn(),
        'vector_version='.$pdo->query('SELECT vector_version()')->fetchColumn(),
    ];

    // The guard tested the SAPI name before looking at any file: the path
    // does not matter, only the refusal does.
    try {
        $pdo->loadExtension('/usr/local/lib/vector.so');
        $lines[] = 'loadExtension=ok';
    } catch (PDOException $e) {
        $lines[] = 'loadExtension-ERR='.$e->getMessage();
    }

    // sqlite-vector 1.2.0 requires the options, and vector_full_scan
    // requires vector_init first, on every connection.
    $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, e BLOB)');
    $pdo->exec("INSERT INTO t (e) VALUES (vector_as_f32('[1,0]')), (vector_as_f32('[0,1]')), (vector_as_f32('[0.9,0.1]'))");
    $pdo->query("SELECT vector_init('t', 'e', 'type=FLOAT32,dimension=2,distance=COSINE')")->fetchColumn();

    $expected = [1, 3];
    $rowids = [];
    $statement = $pdo->query("SELECT rowid, distance FROM vector_full_scan('t', 'e', vector_as_f32('[1,0]'), 2)");
    while ($row = $statement->fetch(PDO::FETCH_NUM)) {
        $rowids[] = (int) $row[0];
        $lines[] = sprintf('knn rowid=%d distance=%s', $row[0], $row[1]);
    }
    $lines[] = 'knn_expected_rowids='.implode(',', $expected);
    $lines[] = 'knn_result='.($rowids === $expected ? 'OK' : 'MISMATCH');

    header('Content-Type: text/plain; charset=utf-8');
    echo implode("\n", $lines), "\n";
};

if (function_exists('frankenphp_handle_request')) {
    // True after a request was handled, false when the server shuts down.
    while (frankenphp_handle_request($handler)) {
        // Between two requests: nothing to do, the thread waits for the next.
    }

    return;
}

$handler();
