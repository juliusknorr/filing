<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Searches through the real Unified Search with real files and shares. Use a disposable Nextcloud with Filing enabled:
// php apps/filing/tests/server/search.php /var/www/html
// Creates two temporary accounts and removes them again.

use OCA\Filing\Service\Library;
use OCA\Filing\Service\SavedFilters;
use OCP\Constants;
use OCP\Files\IRootFolder;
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

$uid = 'filing-test-' . bin2hex(random_bytes(4));
$users = Server::get(IUserManager::class);
$owner = $users->createUser($uid, bin2hex(random_bytes(16)));
$guest = $users->createUser($uid . '-guest', bin2hex(random_bytes(16)));
$db = Server::get(IDBConnection::class);
$composer = Server::get(\OC\Search\SearchComposer::class);
try {
	Server::get(IUserSession::class)->setUser($owner);
	\OC_Util::setupFS($uid);
	$home = Server::get(IRootFolder::class)->getUserFolder($uid);
	$library = Server::get(Library::class);
	$saved = Server::get(SavedFilters::class);
	$search = fn (string $term, $user = null, int $limit = 5, $cursor = null): array => json_decode(json_encode($composer->search($user ?? $owner, 'filing',
		new \OC\Search\SearchQuery($composer->buildFilterList('filing', ['term' => $term]), 1, $limit, $cursor, '', []))), true);
	$titles = fn (string $term, $user = null): array => array_column($search($term, $user)['entries'], 'title');

	$bills = $home->newFolder('Bills');
	for ($i = 0; $i < 7; $i++) {
		$bills->newFile("Größe 5%_$i.pdf", 'synthetic');
	}
	same($titles('größe'), [], 'No library yet');
	$library->run($uid, 'add', $bills->getId());
	$library->work($uid, 60);
	$page = $search('GRÖßE 5%_');
	same([count($page['entries']), $page['isPaginated'], $page['cursor']], [5, true, 5], 'First page');
	$rest = $search('GRÖßE 5%_', null, 5, '5');
	same([array_column($rest['entries'], 'title'), $rest['cursor']], [['Größe 5%_1.pdf', 'Größe 5%_0.pdf'], null], 'Last page');
	same($titles('5_%'), [], 'Literal wildcards');
	same(str_ends_with($page['entries'][0]['resourceUrl'], '/apps/filing/#document/' . $bills->get('Größe 5%_6.pdf')->getId()), true, 'Link');

	$id = $saved->change($uid, 'add', '', 'Größe', '', ['folder' => '/Bills'])[0]['id'];
	same([$saved->change($uid, 'add', '', 'GRÖßE', 'x'), $saved->change($uid, 'rename', $id, 'Große Größe')[0]['filters']], [null, ['folder' => '/Bills']], 'Saved filter');
	same([$titles('große'), $saved->list($guest->getUID())], [['Große Größe'], []], 'Saved filter by name');

	$shares = Server::get(IManager::class);
	$share = $shares->newShare();
	$share->setNode($bills->get('Größe 5%_3.pdf'))->setShareType(IShare::TYPE_USER)->setSharedWith($guest->getUID())->setSharedBy($uid)
		->setPermissions(Constants::PERMISSION_READ);
	$shares->createShare($share);
	same([$titles('5%_3'), $titles('5%_3', $guest), $titles('große', $guest)], [[], [], []], 'Shared document and other account');
	$bills->get('Größe 5%_4.pdf')->move($home->getPath() . '/moved 5%_4.pdf');
	same([$titles('5%_4'), $titles('5%_2')], [[], ['Größe 5%_2.pdf']], 'Moved out');
	echo ' ' . $db->getDatabaseProvider() . "\n";
} finally {
	$q = $db->getQueryBuilder();
	$q->delete('filing_documents')->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)))->executeStatement();
	$owner->delete();
	$guest->delete();
}
