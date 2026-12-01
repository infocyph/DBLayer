<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Exceptions\ConnectionException;

$backend = getenv('DB_BACKEND');
$root = getenv('DBLAYER_TEST_TLS_ROOT');
if (!in_array($backend, ['mysql', 'mariadb'], true) || $root === false || $root === '') {
    throw new RuntimeException('Missing native TLS fixture configuration.');
}

$config = [
    'driver' => $backend,
    'host' => '127.0.0.1',
    'port' => 3308,
    'database' => 'dblayer',
    'username' => 'dblayer',
    'password' => 'dblayer',
    'ssl_ca' => $root . '/ca.crt',
    'ssl_verify_server_cert' => true,
    'security' => ['require_tls' => true],
];

$connection = new Connection(ConnectionConfig::fromArray($config), 'native-tls');
try {
    // SHOW is a vendor status command, not a structured SELECT. Inspect the
    // native handle directly to verify negotiated encryption independently.
    $statement = $connection->getPdo()->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
    if ($statement === false) {
        throw new RuntimeException('Unable to inspect negotiated TLS.');
    }
    $cipher = $statement->fetchColumn(1);
    if (!is_string($cipher) || $cipher === '' || $connection->scalar('select 1') !== 1) {
        throw new RuntimeException('Verified encrypted connection failed.');
    }
    fwrite(STDOUT, "Verified TLS cipher: $cipher\n");
} finally {
    $connection->disconnect();
}

foreach ([
    'wrong CA' => ['ssl_ca' => $root . '/wrong.crt'],
    'wrong host identity' => ['host' => '127.0.0.2'],
] as $label => $override) {
    $invalid = new Connection(ConnectionConfig::fromArray(array_replace($config, $override)), 'invalid-peer');
    try {
        $invalid->getPdo();
    } catch (ConnectionException) {
        fwrite(STDOUT, "Rejected $label\n");
        continue;
    } finally {
        $invalid->disconnect();
    }

    throw new RuntimeException("Native TLS accepted $label.");
}
