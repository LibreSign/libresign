<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// The other request of ConcurrentGroupPolicyTest: tries one policy change for each line received.

use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCP\App\IAppManager;
use OCP\IDBConnection;
use OCP\Server;

[, $serverRoot, $method, $arguments] = $argv;
$arguments = json_decode($arguments, true, flags: JSON_THROW_ON_ERROR);

require $serverRoot . '/lib/base.php';
Server::get(IAppManager::class)->loadApp('libresign');
$source = Server::get(PolicySource::class);
$source->loadGroupPolicyConfig($arguments[0], $arguments[1]);

// Give up on a locked record instead of waiting for it, so the test knows that the change was tried.
$db = Server::get(IDBConnection::class);
$db->executeStatement(match ($db->getDatabaseProvider()) {
	IDBConnection::PLATFORM_SQLITE => 'PRAGMA busy_timeout = 100',
	IDBConnection::PLATFORM_POSTGRES => "SET lock_timeout = '100ms'",
	default => 'SET SESSION innodb_lock_wait_timeout = 1',
});

fwrite(STDOUT, "ready\n");
while (fgets(STDIN) !== false) {
	try {
		$source->{$method}(...$arguments);
		fwrite(STDOUT, "changed\n");
	} catch (\Throwable $e) {
		fwrite(STDERR, $e->getMessage() . "\n");
		fwrite(STDOUT, "refused\n");
	}
}
