<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Lists documents that wait in watched folders and reads long PDFs. Needs the local extraction tools.
// Use a disposable Nextcloud with Filing enabled: php apps/filing/tests/server/inbox.php /var/www/html
// Creates temporary accounts and removes them again.

use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Extractor;
use OCA\Filing\Service\Inbox;
use OCA\Filing\Service\Journal;
use OCP\Files\Folder;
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

/** One page per text. An empty text makes a blank page. */
function pdf(array $pages): string {
	$parts = ['<</Type/Catalog/Pages 2 0 R>>', '', '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>'];
	$kids = '';
	foreach ($pages as $text) {
		$content = $text === '' ? '' : "BT /F1 3 Tf 3 TL 20 820 Td (" . str_replace("\n", ") Tj T* (", $text) . ') Tj ET';
		$parts[] = '<</Length ' . strlen($content) . ">>stream\n$content\nendstream";
		$parts[] = '<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]/Contents ' . count($parts) . ' 0 R/Resources<</Font<</F1 3 0 R>>>>>>';
		$kids .= count($parts) . ' 0 R ';
	}
	$parts[1] = '<</Type/Pages/Kids[' . $kids . ']/Count ' . count($pages) . '>>';
	$file = "%PDF-1.4\n";
	$table = '';
	foreach ($parts as $i => $part) {
		$table .= sprintf("%010d 00000 n \n", strlen($file));
		$file .= ($i + 1) . " 0 obj$part" . "endobj\n";
	}
	$count = count($parts) + 1;
	return $file . "xref\n0 $count\n0000000000 65535 f \n{$table}trailer<</Size $count/Root 1 0 R>>\nstartxref\n" . strlen($file) . "\n%%EOF";
}

$users = Server::get(IUserManager::class);
$uid = 'filing-test-' . bin2hex(random_bytes(4));
$other = $users->createUser($uid . '-other', bin2hex(random_bytes(16)));
$user = $users->createUser($uid, bin2hex(random_bytes(16)));
try {
	Server::get(IUserSession::class)->setUser($user);
	\OC_Util::setupFS($uid);
	$home = Server::get(IRootFolder::class)->getUserFolder($uid);
	$config = Server::get(IConfig::class);
	$list = fn (int $limit = 50, string $path = ''): ?array => Server::get(Inbox::class)->list($uid, $limit, $path);
	$paths = fn (?array $result): array => array_column($result['documents'], 'current');
	same($list(), ['documents' => [], 'total' => 0, 'proposals' => []], 'Nothing is watched');

	[$scans, $mail, $archive, $loose] = array_map(fn (string $name): Folder => $home->newFolder($name), ['Scans', 'Mail', 'Archive', 'Loose']);
	foreach ([$scans, $mail] as $folder) {
		$config->setUserValue($uid, 'filing', 'watch_' . $folder->getId(), '{}');
	}
	$files = [];
	foreach (['Scans/a.pdf' => 100, 'Mail/b.JPG' => 300, 'Scans/c.png' => 200, 'Scans/.d.pdf' => 400, 'Scans/e.txt' => 500, 'Loose/f.pdf' => 600] as $path => $time) {
		$files[$path] = $home->newFile($path, $path);
		$files[$path]->touch($time);
	}
	$home->newFolder('Scans/Sub')->newFile('g.pdf', 'g');
	same($paths($list()), ['Mail/b.JPG', 'Scans/c.png', 'Scans/a.pdf'], 'Documents directly in the watched folders, the newest first');
	$row = $list()['documents'][1];
	same($row, ['id' => (string)$files['Scans/c.png']->getId(), 'basename' => 'c.png', 'current' => 'Scans/c.png', 'etag' => $home->get('Scans/c.png')->getEtag()], 'Row');
	$short = $list(1);
	same([$paths($short), $short['total']], [['Mail/b.JPG'], 3], 'Limit');
	same(count($list(0)['documents']), 1, 'Invalid limit');

	// One folder, for the menu in Files. It does not have to be watched.
	same($paths($list(50, '/Loose')), ['Loose/f.pdf'], 'One folder');
	same([$list(50, '/Missing'), $list(50, '/Loose/f.pdf'), $list(50, '/../' . $uid . '-other/files')], [null, null, null], 'No such folder');

	// Filed documents leave the list, also in a watched folder, until they change or the action is undone.
	$journal = Server::get(Journal::class);
	$file = $home->get('Scans/a.pdf');
	$event = $journal->begin($uid, $file, 'Scans/a.pdf', 'Mail/a.pdf', 0, false);
	$file->move($mail->getPath() . '/a.pdf');
	same(count($list()['documents']), 3, 'A move that is not verified yet stays visible');
	same($journal->finish($uid, $event), true, 'Verified');
	same($paths($list()), ['Mail/b.JPG', 'Scans/c.png'], 'Filed');
	same($list()['total'], 2, 'Total without filed documents');
	$file = $home->get('Mail/a.pdf');
	$undo = $journal->begin($uid, $file, 'Mail/a.pdf', 'Scans/a.pdf', $event, false);
	$file->move($scans->getPath() . '/a.pdf');
	$journal->finish($uid, $undo);
	same(in_array('Scans/a.pdf', $paths($list()), true), true, 'Undone');
	same(Server::get(Inbox::class)->list($uid . '-other', 50), ['documents' => [], 'total' => 0, 'proposals' => []], 'Another account');

	// Documents that AI did not get yet.
	$config->setUserValue($uid, 'filing', 'ai_' . $scans->getId(), 'on');
	$unsent = fn (): array => Server::get(Inbox::class)->unsent($uid, $scans->getId());
	same(count($unsent()), 2, 'Nothing sent');
	Server::get(Classifier::class)->queue($uid, $scans->getId(), [$home->get('Scans/c.png')->getId()]);
	same($unsent(), [$home->get('Scans/a.pdf')->getId()], 'The rest');

	// Long and partly empty documents. Rules only act on complete text.
	$read = function (string $name, array $pages) use ($archive): ?array {
		return Server::get(Extractor::class)->read($archive->newFile($name, pdf($pages)));
	};
	same($read('short.pdf', ['First', 'Second']), ['text' => "First\nSecond", 'ocr' => false, 'complete' => true], 'All pages');
	$long = $read('long.pdf', ['Page one', 'Page two', 'Page three', 'Page four', 'Page five', 'Page six', 'Page seven']);
	same([str_contains($long['text'], 'Page six'), str_contains($long['text'], 'seven'), $long['complete']], [true, false, false], 'The first six pages');
	$blank = $read('blank.pdf', ['First', '', 'Third']);
	same([$blank['text'], $blank['complete']], ["First\nThird", false], 'A page without text');
	same($read('empty.pdf', ['']), null, 'No text at all');
	$wide = $read('wide.pdf', array_fill(0, 3, rtrim(str_repeat(str_repeat('words and more ', 8) . "\n", 250))));
	same([strlen($wide['text']) <= 65536, strlen($wide['text']) > 60000, $wide['complete']], [true, true, false], 'Long text is cut');

	// Large PDFs are read, large images are not. The broken end does not matter to the tools.
	$large = $archive->newFile('large.pdf', pdf(['Large']) . "\n%" . str_repeat('x', 11000000));
	same(Server::get(Extractor::class)->read($large)['text'], 'Large', 'Large PDF');
	$large->putContent(str_repeat('x', 52428801));
	same(Server::get(Extractor::class)->read($large), null, 'Too large');
	$large->delete();

	$started = microtime(true);
	for ($i = 0; $i < 100; $i++) {
		$scans->newFile("many $i.pdf", 'x');
	}
	$created = microtime(true);
	same($list(500)['total'], 103, 'Many documents');
	printf(" %d ms for 103 documents (%d ms to create them), %s\n", (microtime(true) - $created) * 1000, ($created - $started) * 1000, Server::get(IDBConnection::class)->getDatabaseProvider());
} finally {
	$user->delete();
	$other->delete();
}
