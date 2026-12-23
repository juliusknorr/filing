<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Runs the real search provider, library and saved filters. The library test brings the database and file replacements.

namespace OCP;
interface IL10N {}
interface IURLGenerator {}
interface IPreview {}
interface IUser {}

namespace OCP\Files;
interface IMimeTypeDetector {}

namespace OCP\Search;
interface IProvider {}
interface ISearchQuery {}
class SearchResult {
	private function __construct(public string $name, public array $entries, public int|string|null $cursor = null) {}
	public static function complete($name, $entries) { return new self($name, $entries); }
	public static function paginated($name, $entries, $cursor) { return new self($name, $entries, $cursor); }
}
class SearchResultEntry {
	public function __construct(public string $thumbnailUrl, public string $title, public string $subline, public string $resourceUrl,
		public string $icon = '', public bool $rounded = false) {}
}

namespace Test;

require_once __DIR__ . '/library.php';
foreach (['Service/SavedFilters', 'Search/DocumentProvider'] as $file) {
	require_once __DIR__ . '/../lib/' . $file . '.php';
}

use OCA\Filing\Search\DocumentProvider;
use OCA\Filing\Service\Extractor;
use OCA\Filing\Service\Filer;
use OCA\Filing\Service\Library;
use OCA\Filing\Service\SavedFilters;
use OCA\Filing\Service\Tags;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;

/** Stands in for the server classes that only format names and links. */
class Server implements \OCP\IL10N, \OCP\IURLGenerator, \OCP\IPreview, \OCP\Files\IMimeTypeDetector {
	public function t($text) { return $text; }
	public function getAbsoluteURL($url) { return 'https://cloud' . $url; }
	public function imagePath($app, $file) { return "/$app/$file"; }
	public function linkToRouteAbsolute($route, $parameters = []) { return "https://cloud/$route" . ($parameters ? '?' . http_build_query($parameters) : ''); }
	public function detectPath($name) { return str_ends_with($name, '.pdf') ? 'application/pdf' : 'image/png'; }
	public function mimeTypeIcon($type) { return "/icons/$type.svg"; }
	public function isMimeSupported($type) { return $type === 'image/png'; }
}
class Account implements \OCP\IUser {
	public function __construct(private string $uid) {}
	public function getUID() { return $this->uid; }
}
class Query implements \OCP\Search\ISearchQuery {
	public function __construct(private string $term, private int $limit, private int|string|null $cursor) {}
	public function getTerm() { return $this->term; }
	public function getLimit() { return $this->limit; }
	public function getCursor() { return $this->cursor; }
}
class UserConfig extends \OCP\Config\IUserConfig {
	private array $values = [];
	public function getValueArray($uid, $app, $key, $default, $lazy) { return $this->values[$uid] ?? $default; }
	public function setValueArray($uid, $app, $key, $value, $lazy) { $this->values[$uid] = $value; }
}
class Database extends \OCP\IDBConnection {
	public int $queries = 0;
	public function getQueryBuilder() { $this->queries++; return parent::getQueryBuilder(); }
}

$db = new Database();
$home = new Folder('/alice/files', null);
$bills = new Folder('Bills', $home);
[$config, $tags, $extractor, $locks, $server] = [new \OCP\IConfig(), new Tags(), new Extractor(), new \OCP\Lock\ILockingProvider(), new Server()];
$library = new Library($db, new \OCP\Files\IRootFolder($home), $config, new \OCP\Config\IUserConfig(), new Filer(), $extractor, $tags, $locks, new \Psr\Log\LoggerInterface());
$saved = new SavedFilters(new UserConfig(), $locks);
$provider = fn (?string $uid) => new DocumentProvider($uid, $library, $saved, $server, $server, $server, $server);
$search = fn (string $term, int $limit = 5, int|string|null $cursor = null, string $uid = 'alice') => $provider($uid)->search(new Account($uid), new Query($term, $limit, $cursor));
$titles = fn (string $term, int $limit = 25, string $uid = 'alice') => array_column($search($term, $limit, null, $uid)->entries, 'title');

// Accounts without a library cost no query, and the provider is hidden for them.
same([$titles('acme'), $provider('alice')->getOrder('files.view.index', []), $provider(null)->getOrder('', []), $db->queries], [[], null, null, 0], 'No library');

$files = [];
for ($i = 0; $i < 12; $i++) {
	$files[$i] = new File(sprintf('scan%02d.pdf', $i), $bills);
	$extractor->texts[$files[$i]->name] = sprintf("Acme\nInvoice number: R-%d\n2026-%02d-01\nSecret phrase", 100 + $i, 1 + $i);
}
$photo = new File('Übersicht.png', $bills);
$library->run('alice', 'add', $bills->id);
$library->work('alice', 60);
same([$provider('alice')->getOrder('files.view.index', []) > 0, $provider('alice')->getOrder('filing.page.index', []) < 0], [true, true], 'Order');

// Names, senders, references, tags and text are searched. The text itself is never returned.
$entry = $search('r-103')->entries[0];
same((array)$entry, ['thumbnailUrl' => '', 'title' => 'scan03.pdf', 'subline' => 'Acme · Invoice · 2026-04-01',
	'resourceUrl' => 'https://cloud/filing.page.index#document/' . $files[3]->id, 'icon' => 'https://cloud/icons/application/pdf.svg', 'rounded' => false], 'Entry');
same([$titles('SCAN04'), count($titles('acme')), count($titles('secret PHRASE')), $titles('  übersicht ')], [['scan04.pdf'], 12, 12, ['Übersicht.png']], 'Fields');
same($search('übersicht')->entries[0]->thumbnailUrl, 'https://cloud/core.Preview.getPreviewByFileId?fileId=' . $photo->id . '&x=64&y=64', 'Preview');
same(str_contains(json_encode($search('secret')), 'phrase'), false, 'Text in a result');
[$tags->labels, $tags->files] = [[7 => 'Steuer'], [$files[5]->id => ['7']]];
$library->retag([$files[5]->id]);
$library->work('alice', 60);
same($titles('steuer'), ['scan05.pdf'], 'Tag');

// Very short terms return nothing, except for scripts that need only one character.
$db->queries = 0;
same([$titles(''), $titles('  '), $titles('a'), $db->queries], [[], [], [], 0], 'Short terms');
$extractor->texts['kanji.pdf'] = '税';
new File('kanji.pdf', $bills);
$library->run('alice', 'rescan');
$library->work('alice', 60);
same([$titles('税'), $titles('%%'), $titles('nothing like this')], [['kanji.pdf'], [], []], 'Single character and wildcards');

// Pages follow the list order without gaps or repetitions, and a full last page ends the result.
foreach ([5 => [5, 5, 2], 4 => [4, 4, 4], 25 => [12]] as $limit => $expected) {
	[$sizes, $seen, $cursor] = [[], [], null];
	do {
		$page = $search('acme', $limit, $cursor);
		$sizes[] = count($page->entries);
		array_push($seen, ...array_column($page->entries, 'title'));
		$cursor = $page->cursor;
	} while ($cursor !== null);
	same([$sizes, $seen], [$expected, array_map(fn ($i) => sprintf('scan%02d.pdf', $i), range(11, 0))], 'Pages of ' . $limit);
}
same([count($search('acme', 5, -3)->entries), count($search('acme', 5, 'x')->entries), $search('acme', 5, 99)->entries], [5, 5, []], 'Invalid cursors');

// Matching saved filters come first and count towards the page size.
$ids = [];
foreach (['Acme bills', 'Other', 'My ACME'] as $name) {
	$ids[$name] = array_column($saved->change('alice', 'add', '', $name, 'x'), 'id', 'name')[$name];
}
$saved->change('bob', 'add', '', 'Acme of Bob', 'x');
$page = $search('acme', 3);
same([array_column($page->entries, 'title'), $page->cursor], [['Acme bills', 'My ACME', 'scan11.pdf'], 3], 'Saved filters first');
same([$page->entries[0]->resourceUrl, $page->entries[0]->subline], ['https://cloud/filing.page.index#filter/' . $ids['Acme bills'], 'Saved filter'], 'Filter entry');
foreach ([1, 2, 3, 5] as $limit) {
	[$seen, $cursor] = [[], null];
	do {
		$page = $search('acme', $limit, $cursor);
		same(count($page->entries) <= $limit, true, 'Limit');
		array_push($seen, ...array_column($page->entries, 'title'));
		$cursor = $page->cursor;
	} while ($cursor !== null);
	same($seen, ['Acme bills', 'My ACME', ...array_map(fn ($i) => sprintf('scan%02d.pdf', $i), range(11, 0))], 'Filters and documents by ' . $limit);
}

// Files that stopped being private or left the library disappear at once, before the index is updated.
$files[11]->shared = true;
$files[10]->parent = $home;
unset(Node::$all[$files[9]->id]);
same([$titles('scan11'), $titles('scan10'), $titles('scan09'), $search('scan11')->cursor], [[], [], [], null], 'No access');
same(array_slice($titles('acme'), 2, 2), ['scan08.pdf', 'scan07.pdf'], 'Accessible documents stay');

// Another account finds neither documents nor filters, even with the same folder in its settings.
same($titles('acme', 25, 'bob'), [], 'Other account without a library');
$config->values['bob'] = $config->values['alice'];
same($titles('acme', 25, 'bob'), ['Acme of Bob'], 'Other account');
