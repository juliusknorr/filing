<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Files a new upload with a rule, using the real lock provider. Run it on PostgreSQL without a memory cache too,
// because only strict databases reject lock keys that are too long. Use a disposable Nextcloud with Filing enabled:
// php apps/filing/tests/server/filing.php /var/www/html
// Creates a temporary account and removes it again.

use OCA\Filing\Service\Filer;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

require_once ($argv[1] ?? '/var/www/html') . '/lib/base.php';
set_exception_handler(function (\Throwable $error): void {
	fwrite(STDERR, $error . "\n");
	exit(1);
});

function same(mixed $actual, mixed $expected, string $message): void {
	if ($actual !== $expected) {
		throw new \RuntimeException($message . ': ' . json_encode($actual) . ' instead of ' . json_encode($expected));
	}
	echo '.';
}

$uid = 'filing-test-' . bin2hex(random_bytes(4));
$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(16)));
$db = Server::get(IDBConnection::class);
try {
	Server::get(IUserSession::class)->setUser($user);
	\OC_Util::setupFS($uid);
	$home = Server::get(IRootFolder::class)->getUserFolder($uid);
	$inbox = $home->newFolder('Scans');
	$target = $home->newFolder('Filed');
	$config = Server::get(IConfig::class);
	$config->setUserValue($uid, 'filing', 'watch_' . $inbox->getId(), '{}');
	$rules = json_encode(['rules' => [['conditions' => [['field' => 'name', 'op' => 'starts', 'value' => 'auto']], 'match' => 'all', 'priority' => 5,
		'enabled' => true, 'tags' => [], 'grouping' => '', 'pattern' => '', 'target' => $target->getId(), 'generation' => 'test']]]);
	$config->setUserValue($uid, 'filing', 'rule_' . $inbox->getId(), $rules);
	$file = $inbox->newFile('auto.pdf', 'synthetic');
	Server::get(Filer::class)->process($uid, $inbox->getId(), $file->getId(), $file->getEtag(), hash('sha256', $rules));
	same([$home->nodeExists('Filed/auto.pdf'), $home->nodeExists('Scans/auto.pdf')], [true, false], 'Filed upload');

	$history = function () use ($db, $uid): int {
		$q = $db->getQueryBuilder();
		return (int)$q->select($q->func()->count('*'))->from('filing_history')->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)))
			->executeQuery()->fetchOne();
	};
	same($history(), 1, 'History');
	$user->delete();
	same($history(), 0, 'Deleted account');
	echo ' ' . $db->getDatabaseProvider() . "\n";
} finally {
	$user->delete();
}
