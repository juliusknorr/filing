<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Runs the real suggestion, library and rule services on in-memory SQLite. Only the used parts of the public API are replaced.

namespace OCP\DB\QueryBuilder;
interface IQueryBuilder {
	public const PARAM_INT_ARRAY = 101;
	public const PARAM_STR_ARRAY = 102;
}

namespace OCP;
class Builder implements DB\QueryBuilder\IQueryBuilder {
	private string $table = '';
	private array $columns = [];
	private array $where = [];
	private array $order = [];
	private array $params = [];
	private string $group = '';
	private int $limit = -1;
	public function __construct(private \PDO $pdo) {}
	public function createNamedParameter($value, $type = null): string {
		$names = [];
		foreach (is_array($value) ? $value : [$value] as $item) {
			$names[] = $name = ':p' . count($this->params);
			$this->params[$name] = $item;
		}
		return is_array($value) ? '(' . implode(',', $names ?: ['NULL']) . ')' : $names[0];
	}
	public function expr() { return $this; }
	public function func() { return $this; }
	public function count($of) { return "COUNT($of)"; }
	public function orX(...$parts) { return '(' . implode(' OR ', $parts) . ')'; }
	public function andX(...$parts) { return '(' . implode(' AND ', $parts) . ')'; }
	public function __call($name, $args) {
		$operators = ['eq' => '=', 'neq' => '<>', 'in' => 'IN', 'notIn' => 'NOT IN', 'like' => 'LIKE'];
		return "$args[0] $operators[$name] $args[1]" . ($name === 'like' ? " ESCAPE '\\'" : '');
	}
	public function select(...$columns) { $this->columns = $columns; return $this; }
	public function selectDistinct($column) { return $this->select('DISTINCT ' . $column); }
	public function selectAlias($column, $alias) { $this->columns[] = "$column AS $alias"; return $this; }
	public function from($table) { $this->table = $table; return $this; }
	public function where($condition) { $this->where = [$condition]; return $this; }
	public function andWhere($condition) { $this->where[] = $condition; return $this; }
	public function groupBy(...$columns) { $this->group = ' GROUP BY ' . implode(',', $columns); return $this; }
	public function orderBy($column, $direction = 'ASC') { $this->order = ["$column $direction"]; return $this; }
	public function addOrderBy($column, $direction = 'ASC') { $this->order[] = "$column $direction"; return $this; }
	public function setMaxResults($limit) { $this->limit = $limit; return $this; }
	public function executeQuery() {
		$rows = $this->pdo->prepare('SELECT ' . implode(',', $this->columns) . " FROM $this->table WHERE " . implode(' AND ', $this->where) . $this->group
			. ($this->order ? ' ORDER BY ' . implode(',', $this->order) : '') . " LIMIT $this->limit");
		$rows->execute($this->params);
		return new Result($rows);
	}
}
class Result {
	public function __construct(private \PDOStatement $rows) {}
	public function fetchAllAssociative() { return $this->rows->fetchAll(\PDO::FETCH_ASSOC); }
	public function fetchFirstColumn() { return $this->rows->fetchAll(\PDO::FETCH_COLUMN); }
}
class IDBConnection {
	public \PDO $pdo;
	public function __construct() {
		$this->pdo = new \PDO('sqlite::memory:');
		$this->pdo->exec('PRAGMA case_sensitive_like = 1');
		$this->pdo->exec('CREATE TABLE filing_documents (id INTEGER PRIMARY KEY, user_id TEXT, file_id INTEGER, revision TEXT, state TEXT, body TEXT,
			metadata TEXT, overrides TEXT, due INTEGER, folder TEXT, name TEXT, sender TEXT, kind TEXT, doc_date TEXT, tags TEXT, terms TEXT, digest TEXT)');
	}
	public function getQueryBuilder() { return new Builder($this->pdo); }
	public function escapeLikeParameter($value) { return addcslashes($value, '\\_%'); }
}
class IConfig {
	public array $values = [];
	public function getUserValue($uid, $app, $key, $default = '') { return $this->values[$uid][$key] ?? $default; }
	public function getUserKeys($uid, $app) { return array_keys($this->values[$uid] ?? []); }
}

namespace OCP\Config;
class IUserConfig {}

namespace OCP\Lock;
class ILockingProvider {}

namespace Psr\Log;
class LoggerInterface {}

namespace OCP\Files;
abstract class Node {
	public static array $all = [];
	private static int $last = 0;
	public int $id;
	public string $etag;
	public bool $shared = false;
	public bool $creatable = true;
	public function __construct(public string $name, public ?Folder $parent) {
		self::$all[$this->id = ++self::$last] = $this;
		$this->etag = 'etag' . $this->id;
	}
	public function getId() { return $this->id; }
	public function getName() { return $this->name; }
	public function getEtag() { return $this->etag; }
	public function getParent() { return $this->parent; }
	public function getMTime() { return 1; }
	public function getPath() { return $this->parent ? $this->parent->getPath() . '/' . $this->name : $this->name; }
	public function isReadable() { return true; }
	public function isCreatable() { return $this->creatable; }
	public function private() { return !$this->shared && (!$this->parent || $this->parent->private()); }
}
class File extends Node {}
class Folder extends Node {
	public function getRelativePath($path) { return substr($path, strlen($this->getPath())); }
	public function getFirstNodeById($id) {
		$node = self::$all[$id] ?? null;
		return $node && str_starts_with($node->getPath() . '/', $this->getPath() . '/') ? $node : null;
	}
	public function get($path) {
		foreach (self::$all as $node) {
			if ($node->getPath() === rtrim($this->getPath() . $path, '/')) {
				return $node;
			}
		}
		return null;
	}
	public function nodeExists($path) { return $this->get($path) !== null; }
	public function getDirectoryListing() { return array_filter(self::$all, fn (Node $node) => $node->parent === $this); }
}
class IRootFolder {
	public function __construct(private array $homes) {}
	public function getUserFolder($uid) { return $this->homes[$uid]; }
}

namespace OCA\Filing\Service;
class Filer { public function privateNode($node, $home, $uid) { return $node->private(); } }
class Tags {}
class Extractor {}

namespace Test;

use OCA\Filing\Service\Filer;
use OCA\Filing\Service\Library;
use OCA\Filing\Service\Suggestions;
use OCP\Files\File;
use OCP\Files\Folder;

foreach (['Classifier', 'Library', 'Naming', 'Rule', 'Suggestions'] as $file) {
	require_once __DIR__ . '/../lib/Service/' . $file . '.php';
}

function same(mixed $actual, mixed $expected, string $message): void {
	if ($actual !== $expected) {
		throw new \RuntimeException($message . ': ' . json_encode($actual) . ' instead of ' . json_encode($expected));
	}
}

foreach ([
	['/Home/Internet', ['/Home/Internet', '', '']],
	['/Home/Internet/2026', ['/Home/Internet', 'year', '2026']],
	['/Home/Internet/2026/03', ['/Home/Internet', 'month', '2026/03']],
	['/Home/Internet/2026/13', ['/Home/Internet/2026/13', '', '']],
	['/Home/2026 Trip', ['/Home/2026 Trip', '', '']],
	['/Home/2026/Trip', ['/Home/2026/Trip', '', '']],
	['/2026', ['/', 'year', '2026']],
] as [$folder, $expected]) {
	same(Suggestions::base($folder), $expected, 'Date folders of ' . $folder);
}
foreach ([
	[['/A' => 5], '/A'], [['/A' => 4], null], [['/A' => 8, '/B' => 2], '/A'], [['/A' => 7, '/B' => 2], null],
	[['/A' => 5, '/B' => 5], null], [[], null],
] as [$folders, $expected]) {
	same(Suggestions::clear($folders), $expected, 'Threshold for ' . json_encode($folders));
}

$alice = new Folder('/alice/files', null);
$bob = new Folder('/bob/files', null);
$db = new \OCP\IDBConnection();
$config = new \OCP\IConfig();
$library = new Library($db, new \OCP\Files\IRootFolder(['alice' => $alice, 'bob' => $bob]), $config, new \OCP\Config\IUserConfig(),
	new Filer(), new \OCA\Filing\Service\Extractor(), new \OCA\Filing\Service\Tags(), new \OCP\Lock\ILockingProvider(), new \Psr\Log\LoggerInterface());
$service = new Suggestions($library, new Filer(), $config, $db);

$folder = function (string $path, Folder $home) use (&$folder): Folder {
	return $path === '/' ? $home : ($home->get($path) ?? new Folder(basename($path), $folder(dirname($path), $home)));
};
$count = 0;
$add = function (string $path, string $sender, string $text, string $kind = 'Invoice', string $uid = 'alice') use ($folder, $db, $alice, $bob, &$count): File {
	$node = new File('scan' . ++$count . '.pdf', $folder($path, $uid === 'alice' ? $alice : $bob));
	$text = $sender . "\n" . $text;
	$db->pdo->prepare('INSERT INTO filing_documents (user_id, file_id, revision, state, body, due, folder, name, sender, kind, doc_date, terms) VALUES (?,?,?,?,?,9,?,?,?,?,?,?)')
		->execute([$uid, $node->id, $node->etag, 'ready', $text, $path, $node->name, $sender, $kind, '', mb_strtolower($path . '/' . $node->name . ' ' . $text)]);
	return $node;
};
$inbox = $folder('/Inbox', $alice);
$config->values = ['alice' => ['library' => json_encode(['ids' => []]), 'watch_' . $inbox->id => '{}'], 'bob' => []];
$find = fn (array $skip = []) => $service->find('alice', $inbox->id, $skip);
$found = fn (array $skip = []) => array_map(fn ($item) => [$item['sender'], $item['kind'], $item['destination']], $find($skip)['suggestions']);

// Nothing to learn from.
same($find(), ['state' => 'library', 'suggestions' => []], 'No library');
$config->values['alice']['library'] = json_encode(['ids' => [$alice->id]]);
for ($i = 0; $i < 4; $i++) {
	$bills[] = $add('/Home/Internet', 'Telekom Deutschland GmbH', 'Invoice internet connection');
}
same($find(), ['state' => 'few', 'suggestions' => []], 'Four documents are too few');
same($service->find('alice', $alice->id), null, 'Folder without a watch');

// Copies of one document are no further evidence.
$bills[] = $extra = $add('/Home/Internet', 'Telekom Deutschland GmbH', 'Invoice internet connection');
$db->pdo->exec("UPDATE filing_documents SET digest = 'same' WHERE file_id IN ($extra->id, {$bills[0]->id})");
same($found(), [], 'Four documents and a copy');
$db->pdo->exec("DELETE FROM filing_documents WHERE file_id = $extra->id");
array_pop($bills);

// Documents of another account neither complete a group nor appear in a result.
for ($i = 0; $i < 6; $i++) {
	$add('/Home/Internet', 'Telekom Deutschland GmbH', 'Invoice internet connection', 'Invoice', 'bob');
	$add('/Secret', 'Secret Clinic', 'Report', 'Other', 'bob');
}
same($find()['state'], 'few', 'Documents of another account');
$bills[] = $add('/Home/Internet', 'Telekom Deutschland GmbH', 'Invoice internet connection');
$suggestion = $find()['suggestions'][0];
same(array_intersect_key($suggestion, array_flip(['destination', 'grouping', 'conditions', 'filed', 'total', 'matched', 'wrong', 'dated'])), [
	'destination' => '/Home/Internet', 'grouping' => '', 'conditions' => [['field' => 'text', 'op' => 'contains', 'value' => 'deutschland telekom']],
	'filed' => 5, 'total' => 5, 'dated' => 5, 'matched' => 5, 'wrong' => 0,
], 'Suggestion');
same(count($find()['suggestions']), 1, 'Only own documents');
same($found([$suggestion['key']]), [], 'Dismissed');

// Unfiled documents in a watched folder do not count against the folder. One misfiled document is named.
for ($i = 0; $i < 10; $i++) {
	$add('/Inbox', 'Telekom Deutschland GmbH', 'Invoice internet connection');
}
$stray = $add('/Home', 'Telekom Deutschland GmbH', 'Invoice internet connection');
$suggestion = $find()['suggestions'][0];
same([$suggestion['filed'], $suggestion['total'], $suggestion['matched'], $suggestion['wrong'], $suggestion['names'], $suggestion['others']],
	[5, 6, 5, 1, [$stray->name], [$stray->id]], 'One exception');
$second = $add('/Home', 'Telekom Deutschland GmbH', 'Invoice internet connection');
same($find(), ['state' => 'none', 'suggestions' => []], 'Two of seven elsewhere');

// The live check decides, not the index.
$second->shared = true;
same($find()['state'], 'none', 'The index still counts the shared document');
$db->pdo->exec("DELETE FROM filing_documents WHERE file_id = $second->id");
same(count($find()['suggestions']), 1, 'Consistent again');
$stray->shared = true;
same($find()['suggestions'][0]['names'], [], 'Shared document is not named');
$bills[0]->shared = true;
same($found(), [], 'Shared document does not count');
$bills[0]->shared = false;
$bills[0]->etag = 'changed';
same($found(), [], 'Outdated text does not count');
$bills[0]->etag = 'etag' . $bills[0]->id;

// The destination has to work for the user.
$internet = $folder('/Home/Internet', $alice);
$internet->creatable = false;
same($found(), [], 'Read-only destination');
$internet->creatable = true;
$config->values['alice']['watch_' . $internet->id] = '{}';
same($found(), [], 'Watched destination');
unset($config->values['alice']['watch_' . $internet->id]);
same(count($found()), 1, 'Usable destination');

// Groups covered by an enabled rule are skipped, and rules are limited to ten per folder.
$rule = fn (string $value, array $more = []) => $more + ['conditions' => [['field' => 'text', 'op' => 'contains', 'value' => $value]], 'match' => 'all', 'target' => 1];
$rules = function (array $rules) use ($config, $inbox): void {
	$config->values['alice']['rule_' . $inbox->id] = json_encode(['rules' => $rules]);
};
foreach ([
	[[$rule('internet')], 0, 'Covered'],
	[[$rule('internet', ['enabled' => false])], 1, 'Disabled rule'],
	[[$rule('deutschland telekom', ['enabled' => false])], 0, 'Same conditions as a disabled rule'],
	[[$rule('electricity')], 1, 'Unrelated rule'],
	[array_fill(0, 9, $rule('electricity')), 1, 'Room for one'],
	[array_fill(0, 10, $rule('electricity')), 0, 'Ten rules'],
] as [$set, $expected, $title]) {
	$rules($set);
	same(count($found()), $expected, $title);
}
$rules([]);

// A sender with two homes is split by type, and the words separate the two.
for ($i = 1; $i <= 6; $i++) {
	$terms = $add('/Insurance/Policies', 'Nordlicht Versicherung', 'Contract terms and annexes', 'Contract');
	$add(sprintf('/Insurance/Bills/2026/%02d', $i), 'Nordlicht Versicherung', sprintf('Invoice premium 2026-%02d-15', $i));
}
$split = array_column($find()['suggestions'], null, 'destination');
same([array_keys($split), $split['/Insurance/Bills']['kind'], $split['/Insurance/Policies']['kind']],
	[['/Insurance/Policies', '/Insurance/Bills', '/Home/Internet'], 'Invoice', 'Contract'], 'Two homes');
same([$split['/Insurance/Bills']['conditions'][0]['value'], $split['/Insurance/Bills']['matched'], $split['/Insurance/Bills']['wrong']],
	['invoice nordlicht versicherung', 6, 0], 'Separating words');
same([$split['/Insurance/Bills']['grouping'], $split['/Insurance/Bills']['dated'], $split['/Insurance/Policies']['grouping']], ['month', 6, ''], 'Month folders');

// A moved document counts where it is now, even before the index follows.
$terms->parent = $folder('/Home', $alice);
$moved = array_column($find()['suggestions'], null, 'destination')['/Insurance/Policies'];
same([$moved['filed'], $moved['total'], $moved['matched']], [5, 6, 5], 'Moved document');
$terms->parent = $folder('/Insurance/Policies', $alice);

// Date folders that do not follow the document date are reported.
for ($i = 0; $i < 5; $i++) {
	$add('/Taxes/2025', 'Finanzamt Kiel', $i ? 'Bescheid 2025-04-0' . $i : 'Bescheid 2025-04-01 2025-05-01', 'Other');
}
$taxes = array_column($find()['suggestions'], null, 'destination')['/Taxes'];
same([$taxes['grouping'], $taxes['filed'], $taxes['dated']], ['year', 5, 4], 'Year folders');

// Words from the assistant are checked in the same way. Weak or invalid ones are refused.
$check = fn (array $words, array $excludes = [], string $pattern = '', string $sender = 'Finanzamt Kiel', string $kind = '')
	=> $service->check('alice', $inbox->id, $sender, $kind, $words, $excludes, $pattern);
$checked = $check(['Bescheid', 'finanzamt'], ['invoice'], '{date} - Finanzamt');
same([$checked['destination'], $checked['conditions'][1], $checked['pattern'], $checked['matched']],
	['/Taxes', ['field' => 'text', 'op' => 'excludes', 'value' => 'invoice'], '{date} - Finanzamt', 5], 'Checked words');
same($check(['finanzamt'], [], '{number}')['pattern'], '', 'Pattern without its field');
foreach ([
	'absent word' => [['telekom']], 'no words' => [[]], 'nested words' => [[['finanzamt']]], 'path' => [['../Secret']], 'wildcard' => [['%%%']],
	'excludes itself' => [['finanzamt'], ['kiel']], 'pattern with a path' => [['finanzamt'], [], '../{date}'],
	'unknown sender' => [['finanzamt'], [], '', 'Unknown'], 'sender of another account' => [['secret'], [], '', 'Secret Clinic'], 'no sender' => [['finanzamt'], [], '', ''],
] as $title => $input) {
	same($check(...$input), null, 'Refused: ' . $title);
}
for ($i = 0; $i < 3; $i++) {
	$add('/Letters', 'Someone ' . $i, 'About the Bescheid of the Finanzamt', 'Other');
}
same($check(['bescheid', 'finanzamt']), null, 'Too many wrong matches');
same($check(['finanzamt', 'kiel'])['wrong'], 0, 'Distinctive words');

// Groups beyond the sample are described by their most recent documents.
for ($i = 0; $i < 60; $i++) {
	$add('/Power', 'Stadtwerke', 'Electricity');
}
$power = $find()['suggestions'][0];
same([$power['destination'], $power['filed'], $power['total'], $power['recent'], $power['limited']], ['/Power', 50, 50, true, true], 'Sample');

// Destinations for the Inbox need less evidence than a rule, but a clear winner.
$scan = $add('/Inbox', 'Telekom Deutschland GmbH', 'Invoice internet connection');
$where = function (string $name, string $category = '', string $sender = '') use ($service, &$scan): array {
	[$found] = $service->destinations('alice', [$scan->id => ['name' => $name, 'category' => $category, 'sender' => $sender, 'folders' => []]]);
	return [$found['path'], $found['reason']];
};
$listed = function (string $path) use ($db, $folder, $alice): Folder {
	$db->pdo->prepare("INSERT INTO filing_documents (user_id, file_id, state, folder, name, due) VALUES ('alice', ?, 'folder', ?, ?, 9)")
		->execute([$folder($path, $alice)->id, dirname($path), basename($path)]);
	return $folder($path, $alice);
};
same($where('scan.pdf'), ['/Home/Internet', 'sender'], 'An archive outside the inbox, from the indexed sender');
same(array_intersect_key($service->destinations('alice', [$scan->id => ['name' => 'scan.pdf', 'category' => '', 'sender' => '', 'folders' => []]])[0], array_flip(['sender', 'amount', 'total'])),
	['sender' => 'Telekom Deutschland GmbH', 'amount' => 5, 'total' => 6], 'Reason');
$scan = new File('new.pdf', $inbox);
same($where('scan.pdf'), [null, 'none'], 'Nothing known about the document');
same($where('Telekom Rechnung Dezember.pdf'), ['/Home/Internet', 'sender'], 'Sender from the name');
same($where('scan.pdf', '', 'Telekom Deutschland GmbH'), ['/Home/Internet', 'sender'], 'Sender from the classification');
same($where('Nordlicht Vertrag.pdf'), ['/Insurance/Policies', 'sender'], 'Type from the name separates two homes');
same($where('Nordlicht.pdf', 'invoice'), ['/Insurance/Bills', 'sender'], 'Month folders count as their parent');
same($where('Nordlicht.pdf'), [null, 'none'], 'Two homes and no type');
same($where('Vodafone Deutschland Rechnung.pdf', '', 'Vodafone Deutschland GmbH'), [null, 'none'], 'Another sender with a shared word');
same($where('scan.pdf', '', 'Deutsche Telekom AG'), ['/Home/Internet', 'sender'], 'The same sender with another word');
for ($i = 0; $i < 3; $i++) {
	$add('/Donations', 'Telekom Stiftung Bonn', 'Thank you', 'Other');
}
same($where('scan.pdf', '', 'Telekom AG'), ['/Home/Internet', 'sender'], 'The closest sender, not the longest');
same($where('Telekom Stiftung Bonn.pdf'), ['/Donations', 'sender'], 'The longest sender in the name');
same($where('Nordlicht Januar.pdf', '', 'Autohaus Winter'), [null, 'none'], 'The name does not overrule a known sender');
$add('/Water', 'Stadtwerke Kiel', 'Water', 'Other');
$add('/Water', 'Stadtwerke Kiel', 'Water', 'Other');
same($where('Stadtwerke Kiel.pdf'), ['/Water', 'sender'], 'The most specific sender');
$listed('/Archiv/Gehaltsabrechnungen');
same($where('Bäckerei.pdf', 'invoice'), [null, 'none'], 'Payslips are no invoices');
$listed('/Archiv/Rechnungen');
same($where('Bäckerei.pdf', 'invoice'), ['/Archiv/Rechnungen', 'name'], 'Plural in another language');
$listed('/Archiv/Verträge');
same($where('Bäckerei.pdf', 'contract'), ['/Archiv/Verträge', 'name'], 'Umlaut');
$listed('/Archiv/2026');
same($where('Bäckerei 2026.pdf'), [null, 'none'], 'Date folders are no match');
$bills = $listed('/Bäckerei/Invoices');
same($where('Bäckerei Rechnung.pdf'), ['/Bäckerei/Invoices', 'name'], 'The parent decides between two folders for a type');
$listed('/Other/Invoices');
same($where('Unbekannt.pdf', 'invoice'), [null, 'tie'], 'Several folders fit');
$listed('/Garten');
same($where('Gärten und Garten.pdf'), ['/Garten', 'name'], 'Sender or topic as folder');
$folder('/Garten', $alice)->shared = true;
same($where('Garten.pdf'), [null, 'none'], 'Shared folder');
same($where('Secret Clinic.pdf'), [null, 'none'], 'Folders of another account');
same($where('Kiosk.pdf'), [null, 'none'], 'No such folder');
$folder('/Inbox/Kiosk', $alice);
same($where('Kiosk.pdf'), ['/Inbox/Kiosk', 'name'], 'Subfolder of the inbox');
$scan->parent = $folder('/Home/Internet', $alice);
same($where('Telekom.pdf'), [null, 'here'], 'Already filed with the others');
$scan->parent = $inbox;
$library = $config->values['alice']['library'];
$config->values['alice']['library'] = json_encode(['ids' => []]);
same($where('Telekom.pdf'), [null, 'library'], 'No library');
same($where('Kiosk.pdf'), ['/Inbox/Kiosk', 'name'], 'Subfolders work without a library');
$config->values['alice']['library'] = $library;
$second = new File('other.pdf', $inbox);
same(array_map(fn (array $found) => [$found['id'], $found['path'], $found['reason']], $service->destinations('alice', [
	$scan->id => ['name' => 'Telekom.pdf', 'category' => '', 'sender' => '', 'folders' => []],
	$second->id => ['name' => 'Kiosk.pdf', 'category' => '', 'sender' => '', 'folders' => []],
	999999 => ['name' => 'Telekom.pdf', 'category' => '', 'sender' => '', 'folders' => []],
])), [[(string)$scan->id, '/Home/Internet', 'sender'], [(string)$second->id, '/Inbox/Kiosk', 'name'], ['999999', null, 'none']], 'Several documents at once');

// Folders from AI are only options if they work for the user. A clear local match stays first.
$options = function (string $name, array $folders, string $category = '') use ($service, &$scan): array {
	[$found] = $service->destinations('alice', [$scan->id => ['name' => $name, 'category' => $category, 'sender' => '', 'folders' => $folders]]);
	return [$found['path'], array_map(fn (array $option) => $option['path'] . (isset($option['new']) ? ' new' : '') . ' ' . $option['reason'], $found['options'])];
};
foreach (['/Home', '/Home/Internet', '/Insurance', '/Insurance/Bills', '/Power', '/Inbox'] as $path) {
	$listed($path);
}
same($options('Telekom.pdf', ['/Power', '/Home/Contracts']), ['/Home/Internet', ['/Home/Internet sender', '/Power ai', '/Home/Contracts new ai']], 'Local match first, new folder last');
same($options('Unbekannt.pdf', ['/Power', '/Insurance'], 'invoice'), ['/Power', ['/Power ai', '/Insurance ai', '/Archiv/Rechnungen name']], 'AI decides between folders that fit equally');
same($options('Unbekannt.pdf', [], 'invoice'), [null, ['/Archiv/Rechnungen name', '/Bäckerei/Invoices name', '/Other/Invoices name']], 'All that fit without AI');
same($options('Kiosk 7.pdf', ['/Home/Contracts', '/Home/Second']), ['/Inbox/Kiosk', ['/Inbox/Kiosk name', '/Home/Contracts new ai']], 'One new folder');
same($options('scan.pdf', ['/Home/Contracts']), [null, ['/Home/Contracts new ai']], 'A new folder is never preselected');
same($options('scan.pdf', ['power/', '/home/Internet/2027']), ['/Power', ['/Power ai', '/Home/Internet ai']], 'Spelling and date folders');
$listed('/Home/Kunde: Meyer');
same($options('scan.pdf', ['/Home/Kunde: Meyer']), ['/Home/Kunde: Meyer', ['/Home/Kunde: Meyer ai']], 'Existing folders can have any name');
$folder('/Home/Hidden share', $alice)->shared = true;
foreach (['/Garten', '/Inbox', '/Garten/New', '/Inbox/New', '/Unknown/New', '/New', '/Home/../Secret', '/Home/..', '/Home/.hidden', '/Home/a:b', "/Home/a\u{202E}b", '/',
	'/Home/Hidden share', '/Home/' . str_repeat('a', 101)] as $path) {
	same($options('scan.pdf', [$path]), [null, []], 'Refused: ' . $path);
}

// Folders for the prompt.
$known = $service->known('alice', $scan->id, "Telekom Deutschland GmbH\nVertrag und Policies");
same($known[0], '/Home/Internet', 'Sender first');
$listed('/Insurance/Policies');
$known = $service->known('alice', $scan->id, 'Your policy: policies, gärten');
same($known[0], '/Insurance/Policies', 'Words of the text');
same(array_values(array_intersect($known, ['/Garten', '/Inbox', '/Secret', '/Home/Internet', '/Power'])), ['/Power'], 'Top level without shared, watched and foreign folders');
same($service->known('alice', 999999, 'Telekom'), [], 'Unknown document');
for ($i = 0; $i < 60; $i++) {
	$listed("/Clubs/Football $i");
	$listed("/Zoo $i");
}
$known = $service->known('alice', $scan->id, 'Football');
same([count(preg_grep('~^/Clubs/Football~', $known)), count($known) <= 51], [30, true], 'Limited');

// Rules cannot use documents with missing pages, so they do not count for rule suggestions. They still show where a document belongs.
$partial = [];
for ($i = 0; $i < 6; $i++) {
	$partial[] = $add('/Leases', 'Hausverwaltung Nord', 'Lease agreement', 'Contract');
}
$senders = fn (): array => array_column($find()['suggestions'], 'sender');
same(in_array('Hausverwaltung Nord', $senders(), true), true, 'Whole text');
foreach ($partial as $node) {
	$db->pdo->prepare("UPDATE filing_documents SET state = 'partial' WHERE file_id = ?")->execute([$node->id]);
}
same(in_array('Hausverwaltung Nord', $senders(), true), false, 'Text with missing pages');
same($where('scan.pdf', '', 'Hausverwaltung Nord'), ['/Leases', 'sender'], 'Destination from text with missing pages');
