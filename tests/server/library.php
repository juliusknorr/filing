<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Runs the library with real files, events, shares and tags. Use a disposable Nextcloud with Filing enabled:
// php apps/filing/tests/server/library.php /var/www/html
// Creates two temporary accounts and one tag, and removes them again.

use OCA\Filing\Service\Library;
use OCP\Constants;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;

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
$tag = Server::get(ISystemTagManager::class)->createTag($uid . ' Tag', true, true);
$db = Server::get(IDBConnection::class);
try {
	Server::get(IUserSession::class)->setUser($owner);
	\OC_Util::setupFS($uid);
	$home = Server::get(IRootFolder::class)->getUserFolder($uid);
	$library = Server::get(Library::class);
	$list = fn (array $filters = [], int $offset = 0) => $library->run($uid, 'list', filters: $filters, offset: $offset);
	$names = function (array $filters = []) use ($list): array {
		$names = array_map(fn ($doc) => $doc['path'], $list($filters)['documents']);
		sort($names);
		return $names;
	};
	$rows = function () use ($db, $uid): int {
		$q = $db->getQueryBuilder();
		return (int)$q->select($q->func()->count('*'))->from('filing_documents')->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)))
			->executeQuery()->fetchOne();
	};
	$set = function (int $id, array $values) use ($db): void {
		$q = $db->getQueryBuilder();
		$q->update('filing_documents')->where($q->expr()->eq('file_id', $q->createNamedParameter($id)));
		foreach ($values as $key => $value) {
			$q->set($key, $q->createNamedParameter($value));
		}
		$q->executeStatement();
	};

	$bills = $home->newFolder('Bills');
	$year = $bills->newFolder('20_26');
	$private = $home->newFolder('Private');
	for ($i = 0; $i < 55; $i++) {
		$year->newFile(sprintf('doc%02d.pdf', $i), 'synthetic');
	}
	same($rows(), 0, 'No library yet');
	$library->run($uid, 'add', $bills->getId());
	$library->run($uid, 'add', $year->getId());
	$library->work($uid, 60);
	$page = $list();
	same([$page['total'], count($page['documents']), $page['next'], $page['pending'], $rows()], [55, 50, 50, 0, 57], 'Overlapping roots');
	$rest = $list([], 50);
	same([count($rest['documents']), $rest['next']], [5, null], 'Second page');
	same(count(array_unique([...array_column($page['documents'], 'id'), ...array_column($rest['documents'], 'id')])), 55, 'Unique documents');

	// Stands in for a document that was read before, so the test also runs without the extraction tools.
	$doc = $year->get('doc07.pdf');
	$set($doc->getId(), ['state' => 'ready', 'body' => 'Kept text ÜBER', 'revision' => $doc->getEtag(), 'due' => 0,
		'metadata' => json_encode(['sender' => 'Detected', 'kind' => 'Invoice', 'date' => '2026-02-03'])]);
	$library->work($uid, 60);
	$library->run($uid, 'edit', $doc->getId(), ['sender' => 'Größe 5%_\\', 'date' => '2025-02-03'], $doc->getEtag());
	foreach ([['sender' => 'Größe 5%_\\'], ['kind' => 'Invoice'], ['date' => '2025'], ['search' => 'GRÖß'], ['search' => '5%_\\'], ['search' => 'über']] as $filter) {
		same($names($filter), ['/Bills/20_26/doc07.pdf'], json_encode($filter));
	}
	same([$names(['sender' => 'Detected']), $names(['search' => '5_%']), $list()['documents'][0]['id']], [[], [], $doc->getId()], 'Edited values');
	$options = $library->run($uid, 'options')['options'];
	same([$options['sender'], $options['date'], $options['folder']], [['Größe 5%_\\'], ['2025-02'], ['/Bills/20_26']], 'Options');
	$library->work($uid, 60);

	// Files change through the normal API. No scan runs from here on.
	$file = $bills->newFile('Übersicht.pdf', 'one');
	$bills->newFile('notes.txt', 'ignored');
	$private->newFile('outside.pdf', 'ignored');
	same([$list()['pending'], $names(['search' => 'übersicht'])], [1, ['/Bills/Übersicht.pdf']], 'Created file');
	$library->work($uid, 60);
	$file->putContent('two, longer');
	same($list()['pending'], 1, 'Written file');
	$library->work($uid, 60);
	$bills->newFolder('20x26')->newFolder('Deep')->newFile('similar.pdf', 'other');
	$library->work($uid, 60);
	$year->move($home->getPath() . '/Bills/Moved');
	same([$list()['pending'], $list()['total']], [56, 57], 'Moved folder is queued');
	$library->work($uid, 60);
	same([$names(['folder' => '/Bills/20_26']), $list(['folder' => '/Bills/Moved'])['total'], $names(['search' => 'über'])],
		[[], 55, ['/Bills/Moved/doc07.pdf', '/Bills/Übersicht.pdf']], 'Moved folder keeps its text');
	$home->get('Bills/20x26')->move($home->getPath() . '/Private/20x26');
	same($names(['search' => 'similar']), [], 'Moved out');
	$library->work($uid, 60);
	same($rows(), 58, 'Rows after moving out');
	$home->get('Private/20x26')->move($home->getPath() . '/Bills/Back');
	$library->work($uid, 60);
	same($names(['search' => 'similar']), ['/Bills/Back/Deep/similar.pdf'], 'Moved in');

	Server::get(ISystemTagObjectMapper::class)->assignTags((string)$doc->getId(), 'files', [$tag->getId()]);
	$library->work($uid, 60);
	same([$names(['tags' => $uid . ' Tag']), $names(['search' => strtoupper($uid)]), $library->run($uid, 'options')['options']['tags']],
		[['/Bills/Moved/doc07.pdf'], ['/Bills/Moved/doc07.pdf'], [$uid . ' Tag']], 'Tag');

	$shares = Server::get(IManager::class);
	$share = $shares->newShare();
	$share->setNode($home->get('Bills/Back'))->setShareType(IShare::TYPE_USER)->setSharedWith($guest->getUID())->setSharedBy($uid)
		->setPermissions(Constants::PERMISSION_READ);
	$share = $shares->createShare($share);
	same($names(['search' => 'similar']), [], 'Shared folder');
	$library->work($uid, 60);
	same($rows(), 58, 'Rows after sharing');
	$shares->deleteShare($share);
	$library->work($uid, 60);
	same($names(['search' => 'similar']), ['/Bills/Back/Deep/similar.pdf'], 'Private again');

	$home->get('Bills/Back')->delete();
	$file->delete();
	$library->work($uid, 60);
	same([$rows(), $list()['total']], [57, 55], 'Deleted folder and file');
	if (class_exists(\OCA\Files_Trashbin\Trashbin::class)) {
		foreach (\OCA\Files_Trashbin\Helper::getTrashFiles('/', $uid) as $item) {
			if ($item->getName() === 'Back') {
				\OCA\Files_Trashbin\Trashbin::restore('Back.d' . $item->getMtime(), 'Back', $item->getMtime());
			}
		}
		$library->work($uid, 60);
		same($names(['search' => 'similar']), ['/Bills/Back/Deep/similar.pdf'], 'Restored folder');
	}

	// A file that appears without events is found by the periodic check.
	$bills->getStorage()->file_put_contents($bills->getInternalPath() . '/silent.pdf', 'no event');
	$bills->getStorage()->getScanner()->scan($bills->getInternalPath());
	$library->work($uid, 60, true);
	same($names(['search' => 'silent']), [], 'Not due yet');
	$set($bills->getId(), ['due' => 1]);
	$library->work($uid, 60, true);
	same($names(['search' => 'silent']), ['/Bills/silent.pdf'], 'Periodic check');

	// Duplicates by content, and by sender and reference. The existing 55 documents share their content.
	$copies = function (int $id) use ($library, $uid): array {
		$copies = array_column($library->run($uid, 'detail', $id)['copies'], 'duplicate', 'path');
		ksort($copies);
		return $copies;
	};
	$page = $list(['duplicates' => '1']);
	same([count($page['documents']), $page['total'], $page['next'], array_unique(array_column($page['documents'], 'duplicate'))], [50, null, 50, ['exact']], 'Duplicates');
	same(count($list(['duplicates' => '1'], 50)['documents']), 5, 'Second page of duplicates');
	$one = $bills->newFile('one.pdf', 'copied content');
	$two = $bills->newFolder('Copies')->newFile('two.pdf', 'copied content');
	$other = $bills->newFile('other.pdf', 'scanned again');
	$bills->newFile('empty1.pdf', '');
	$bills->newFile('empty2.pdf', '');
	$library->work($uid, 60);
	same([$copies($one->getId()), $names(['duplicates' => '1', 'search' => 'empty'])], [['/Bills/Copies/two.pdf' => 'exact'], []], 'Identical content');
	$library->run($uid, 'edit', $one->getId(), ['sender' => 'Überland', 'number' => 'R-1'], $one->getEtag());
	$library->run($uid, 'edit', $other->getId(), ['sender' => 'ÜBERLAND', 'number' => 'r-1'], $other->getEtag());
	same([$copies($one->getId()), $copies($other->getId())],
		[['/Bills/Copies/two.pdf' => 'exact', '/Bills/other.pdf' => 'possible'], ['/Bills/one.pdf' => 'possible']], 'Sender and reference');
	same($names(['duplicates' => '1', 'folder' => '/Bills']), ['/Bills/one.pdf', '/Bills/other.pdf'], 'Duplicates in a folder');
	$library->run($uid, 'edit', $other->getId(), ['number' => ''], $other->getEtag());
	$share = $shares->newShare();
	$share->setNode($two->getParent())->setShareType(IShare::TYPE_USER)->setSharedWith($guest->getUID())->setSharedBy($uid)
		->setPermissions(Constants::PERMISSION_READ);
	$share = $shares->createShare($share);
	same([$copies($one->getId()), $names(['duplicates' => '1', 'folder' => '/Bills']), $list(['search' => 'one.pdf'])['documents'][0]['duplicate']],
		[[], [], null], 'Hidden copy');
	$shares->deleteShare($share);
	$library->work($uid, 60);
	same($copies($one->getId()), ['/Bills/Copies/two.pdf' => 'exact'], 'Copy is private again');
	$two->move($home->getPath() . '/Bills/moved.pdf');
	$library->work($uid, 60);
	same($copies($one->getId()), ['/Bills/moved.pdf' => 'exact'], 'Moved copy');
	$home->get('Bills/moved.pdf')->putContent('different now');
	$library->work($uid, 60);
	same($copies($one->getId()), [], 'Edited copy');

	// The migration queues finished rows. They get a digest and keep their text and edits.
	$set($doc->getId(), ['digest' => null, 'twin' => null]);
	(new \OCA\Filing\Migration\Version0150Date20261223223000($db))->postSchemaChange(new \OC\Migration\NullOutput(), fn () => null, []);
	$library->work($uid, 60);
	$detail = $library->run($uid, 'detail', $doc->getId());
	same([count($detail['copies']), is_int($detail['next']), $detail['documents'][0]['text'], $detail['documents'][0]['sender']], [50, true, 'Kept text ÜBER', 'Größe 5%_\\'], 'Migration');
	// Reading again after an upgrade keeps the text if the file cannot be read this time.
	$reread = function () use ($db, $doc): array {
		$q = $db->getQueryBuilder();
		return array_map('strval', $q->select('state', 'body', 'again')->from('filing_documents')->where($q->expr()->eq('file_id', $q->createNamedParameter($doc->getId())))
			->executeQuery()->fetchAssociative());
	};
	$queued = $bills->get('one.pdf');
	$set($queued->getId(), ['due' => 0]);
	$library->again();
	same($list()['pending'], 1, 'Changed files keep their place at the front');
	$library->run($uid, 'pause');
	$library->work($uid, 60, true);
	same($reread()['again'], '1', 'Not while paused');
	$library->run($uid, 'resume');
	$set($doc->getId(), ['due' => 1]);
	$library->work($uid, 60, true);
	same($reread(), ['state' => 'ready', 'body' => 'Kept text ÜBER', 'again' => '0'], 'Read again');
	foreach (['one.pdf', 'moved.pdf', 'other.pdf', 'empty1.pdf', 'empty2.pdf', 'Copies'] as $name) {
		$home->get('Bills/' . $name)->delete();
	}
	$library->work($uid, 60);

	$library->run($uid, 'direct');
	$library->run($uid, 'remove', $year->getId());
	same($names(), ['/Bills/silent.pdf'], 'Direct children');
	$library->run($uid, 'remove', $bills->getId());
	same([$rows(), $home->nodeExists('Bills/Moved/doc07.pdf')], [0, true], 'Removal keeps files');
	$library->run($uid, 'add', $bills->getId());
	$library->work($uid, 60);
	same($rows() > 0, true, 'Indexed again');
	$owner->delete();
	same($rows(), 0, 'Deleted account');
	echo ' ' . $db->getDatabaseProvider() . "\n";
} finally {
	$q = $db->getQueryBuilder();
	$q->delete('filing_documents')->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)))->executeStatement();
	Server::get(ISystemTagManager::class)->deleteTags([$tag->getId()]);
	$owner->delete();
	$guest->delete();
}
