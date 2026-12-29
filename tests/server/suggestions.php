<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Runs rule suggestions with real files, shares and queries, and prints timings. Use a disposable Nextcloud with Filing enabled:
// php apps/filing/tests/server/suggestions.php /var/www/html [number of documents]
// Creates two temporary accounts and removes them again.

use OCA\Filing\Service\Library;
use OCA\Filing\Service\Suggestions;
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;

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

$total = max(300, (int)($argv[2] ?? 300));
$uid = 'filing-test-' . bin2hex(random_bytes(4));
$users = Server::get(IUserManager::class);
$owner = $users->createUser($uid, bin2hex(random_bytes(16)));
$guest = $users->createUser($uid . '-guest', bin2hex(random_bytes(16)));
$db = Server::get(IDBConnection::class);
$config = Server::get(IConfig::class);
try {
	Server::get(IUserSession::class)->setUser($owner);
	\OC_Util::setupFS($uid);
	$home = Server::get(IRootFolder::class)->getUserFolder($uid);
	$inbox = $home->newFolder('Inbox');
	$archive = $home->newFolder('Arch_ive');
	$config->setUserValue($uid, 'filing', 'watch_' . $inbox->getId(), '{}');
	$config->setUserValue($uid, 'filing', 'library', json_encode(['ids' => [$archive->getId()]]));

	// Every tenth sender uses month folders. "Überall AG" is spread evenly and must not appear.
	// All documents share the words of "Common Service", which makes its wrong matches the most expensive ones.
	$folders = [];
	$filler = implode(' ', array_map(fn (int $i) => 'filler' . $i, range(1, 300)));
	$db->beginTransaction();
	for ($i = 0; $i < $total; $i++) {
		$group = $i % 60;
		$sender = match ($group) { 0 => 'Überall AG', 1 => 'Common Service', default => 'Größe' . chr(97 + $group % 26) . chr(97 + intdiv($group, 26)) . ' GmbH' };
		$month = sprintf('%02d', 1 + intdiv($i, 60) % 12);
		$path = $group === 0 ? 'Folder_' . (2 + intdiv($i, 60) % 58) : 'Folder_' . $group . ($group % 10 === 0 ? '/2026/' . $month : '');
		if (!isset($folders[$path])) {
			$parent = $archive;
			foreach (explode('/', $path) as $name) {
				$parent = $parent->nodeExists($name) ? $parent->get($name) : $parent->newFolder($name);
			}
			$folders[$path] = $parent;
		}
		$file = $folders[$path]->newFile('scan' . $i . '.pdf', 'x');
		$text = "$sender\nInvoice 2026-$month-05\ncommon service $filler";
		$q = $db->getQueryBuilder();
		$q->insert('filing_documents');
		foreach (['user_id' => $uid, 'file_id' => $file->getId(), 'revision' => $file->getEtag(), 'state' => 'ready', 'body' => $text, 'due' => time() + 86400,
			'folder' => '/Arch_ive/' . $path, 'name' => $file->getName(), 'sender' => $sender, 'kind' => 'Invoice', 'doc_date' => "2026-$month-05",
			'terms' => mb_strtolower('/Arch_ive/' . $path . '/' . $file->getName() . ' ' . $text)] as $key => $value) {
			$q->setValue($key, $q->createNamedParameter($value));
		}
		$q->executeStatement();
		if ($i % 500 === 499) {
			// PostgreSQL only updates its statistics for committed rows and is very slow without them.
			$db->commit();
			$db->beginTransaction();
		}
	}
	$db->commit();

	$run = function (string $title, \Closure $call): mixed {
		gc_collect_cycles();
		memory_reset_peak_usage();
		$memory = memory_get_usage();
		$start = microtime(true);
		$result = $call();
		printf("\n%s: %d ms, %.1f MiB ", $title, (microtime(true) - $start) * 1000, (memory_get_peak_usage() - $memory) / 1048576);
		return $result;
	};
	// A library that already covers many groups is the expensive case. Every one of them is opened before it is skipped.
	$suggest = fn (array $skip = []) => Server::get(Suggestions::class)->find($uid, $inbox->getId(), $skip);
	$run('Library page for comparison', fn () => Server::get(Library::class)->run($uid, 'list'));
	$result = $run('Suggestions', $suggest);
	same([$result['state'], count($result['suggestions'])], ['found', 5], 'Suggestions');
	$senders = array_column($result['suggestions'], 'sender');
	same(array_intersect($senders, ['Überall AG', 'Common Service']), [], 'Unsuitable senders');
	foreach ($result['suggestions'] as $suggestion) {
		same([$suggestion['wrong'], $suggestion['filed'] === $suggestion['matched'], $suggestion['dated']], [0, true, $suggestion['filed']], 'Matches');
	}
	// The sender is unknown to the index, so every frequent sender and folder is compared.
	$scan = $inbox->newFile('scan.pdf', 'x')->getId();
	$place = $run('Destination by sender', fn () => Server::get(Suggestions::class)->destinations($uid, [$scan => ['name' => 'Größeka Rechnung.pdf', 'category' => 'invoice', 'sender' => '', 'folders' => ['/Arch_ive/Folder_3', '/Arch_ive/Neu']]])[0]);
	same([$place['path'], $place['reason'], $place['amount'] === $place['total']], ['/Arch_ive/Folder_10', 'sender', true], 'Destination');
	same($run('Destination by name', fn () => Server::get(Suggestions::class)->destinations($uid, [$scan => ['name' => 'Unbekannt.pdf', 'category' => 'invoice', 'sender' => '', 'folders' => []]])[0])['path'], null, 'No destination');
	// The index knows no folders yet. A large archive has thousands.
	$db->beginTransaction();
	for ($i = 0; $i < 5000; $i++) {
		$q = $db->getQueryBuilder();
		$q->insert('filing_documents');
		foreach (['user_id' => $uid, 'file_id' => -1 - $i, 'revision' => 'x', 'state' => 'folder', 'due' => time() + 86400, 'folder' => $i ? '/Arch_ive' : '/', 'name' => $i === 0 ? 'Arch_ive' : ($i < 60 ? 'Folder_' . $i : 'Thema ' . $i)] as $key => $value) {
			$q->setValue($key, $q->createNamedParameter($value));
		}
		$q->executeStatement();
	}
	$db->commit();
	$text = "Größeka GmbH\nThema " . implode(' ', array_map(fn (int $i) => 'wort' . chr(97 + $i % 26) . chr(97 + intdiv($i, 26) % 26), range(1, 600)));
	$known = $run('Folders for the prompt out of 5000', fn () => Server::get(Suggestions::class)->known($uid, $scan, $text));
	same([$known[0], count($known) > 5, count($known) <= 51], ['/Arch_ive/Folder_10', true, true], 'Folders for the prompt');
	$place = $run('Folders of an answer', fn () => Server::get(Suggestions::class)->destinations($uid, [$scan => ['name' => 'scan.pdf', 'category' => '', 'sender' => '', 'folders' => ['/Arch_ive/Folder_3', '/Arch_ive/Neu']]])[0]);
	same([$place['path'], $place['options'][1]['new'] ?? false], ['/Arch_ive/Folder_3', true], 'Folders of an answer');
	$check = fn (array $words, string $sender) => Server::get(Suggestions::class)->check($uid, $inbox->getId(), $sender, '', $words, ['mahnung'], '{date} - Neu');
	$month = $run('Check of other words', fn () => $check(['größe' . chr(97 + 10) . 'a'], 'Größeka GmbH'));
	same([$month['destination'], $month['grouping'], $month['pattern'], $month['wrong']], ['/Arch_ive/Folder_10', 'month', '{date} - Neu', 0], 'Month folders');
	same($check(['common', 'service'], 'Größeka GmbH'), null, 'Words of every document');

	$conditions = [['field' => 'text', 'op' => 'contains', 'value' => 'common service']];
	$config->setUserValue($uid, 'filing', 'rule_' . $inbox->getId(), json_encode(['rules' => [['conditions' => $conditions, 'match' => 'all', 'target' => 1]]]));
	same($run('Fifteen covered groups', $suggest), ['state' => 'none', 'suggestions' => []], 'Covered groups');
	$config->deleteUserValue($uid, 'filing', 'rule_' . $inbox->getId());

	// Sharing takes effect at once, without another index run.
	$first = $result['suggestions'][0];
	$shares = Server::get(IManager::class);
	$share = $shares->newShare();
	$share->setNode($home->get($first['destination']))->setShareType(IShare::TYPE_USER)->setSharedWith($guest->getUID())->setSharedBy($uid)
		->setPermissions(Constants::PERMISSION_READ);
	$share = $shares->createShare($share);
	same(in_array($first['sender'], array_column($suggest()['suggestions'], 'sender'), true), false, 'Shared folder');
	$shares->deleteShare($share);
	same($suggest()['suggestions'][0]['sender'], $first['sender'], 'Private again');
	echo "\n" . $total . ' documents, ' . $db->getDatabaseProvider() . "\n";
} finally {
	if ($db->inTransaction()) {
		$db->rollBack();
	}
	$q = $db->getQueryBuilder();
	$q->delete('filing_documents')->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)))->executeStatement();
	$owner->delete();
	$guest->delete();
}
