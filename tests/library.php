<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Runs the real service and listener on in-memory SQLite. Only the used parts of the public API are replaced.

namespace OCP\DB\QueryBuilder;
interface IQueryBuilder {
	public const PARAM_INT = 1;
	public const PARAM_INT_ARRAY = 101;
	public const PARAM_STR_ARRAY = 102;
}

namespace OCP;
use OCP\DB\QueryBuilder\IQueryBuilder;
class Builder implements IQueryBuilder {
	private string $head = '';
	private array $set = [];
	private array $where = [];
	private array $order = [];
	private array $params = [];
	private string $group = '';
	private string $table = '';
	private int $limit = -1;
	private int $offset = 0;
	public function __construct(private \PDO $pdo) {}
	public function createNamedParameter($value, $type = null): string {
		$names = [];
		foreach (is_array($value) ? $value : [$value] as $item) {
			$names[] = $name = ':p' . count($this->params);
			$this->params[$name] = $item;
		}
		return implode(',', $names ?: ['NULL']);
	}
	public function expr() { return $this; }
	public function func() { return $this; }
	public function count($of) { return "COUNT($of)"; }
	public function __call($name, $args) {
		$operators = ['eq' => '=', 'neq' => '<>', 'gt' => '>', 'lte' => '<=', 'in' => 'IN', 'notIn' => 'NOT IN', 'like' => 'LIKE', 'notLike' => 'NOT LIKE'];
		if ($name === 'orX' || $name === 'andX') {
			return '(' . implode($name === 'orX' ? ' OR ' : ' AND ', $args) . ')';
		}
		if ($name === 'in' || $name === 'notIn') {
			return "$args[0] $operators[$name] ($args[1])";
		}
		return $name === 'isNull' || $name === 'isNotNull' ? $args[0] . ($name === 'isNull' ? ' IS NULL' : ' IS NOT NULL')
			: "$args[0] $operators[$name] $args[1]" . ($name === 'like' ? " ESCAPE '\\'" : ''); // As on Nextcloud's SQLite, notLike has no ESCAPE.
	}
	public function select(...$columns) { $this->head = 'SELECT ' . implode(',', $columns); return $this; }
	public function selectDistinct($column) { return $this->select('DISTINCT ' . $column); }
	public function from($table) { $this->table = " FROM $table"; return $this; }
	public function update($table) { $this->head = "UPDATE $table"; return $this; }
	public function delete($table) { $this->head = "DELETE FROM $table"; return $this; }
	public function set($key, $value) { $this->set[] = "$key = $value"; return $this; }
	public function where($condition) { $this->where = [$condition]; return $this; }
	public function andWhere($condition) { $this->where[] = $condition; return $this; }
	public function groupBy($column) { $this->group = " GROUP BY $column"; return $this; }
	public function having($condition) { $this->group .= " HAVING $condition"; return $this; }
	public function createFunction($call) { return $call; }
	public function getSQL() { return $this->head . $this->table . ' WHERE ' . implode(' AND ', $this->where) . $this->group; }
	public function orderBy($column, $direction = 'ASC') { $this->order = ["$column $direction"]; return $this; }
	public function addOrderBy($column, $direction = 'ASC') { $this->order[] = "$column $direction"; return $this; }
	public function setMaxResults($limit) { $this->limit = $limit; return $this; }
	public function setFirstResult($offset) { $this->offset = $offset; return $this; }
	public function executeStatement() { return $this->run()->rowCount(); }
	public function executeQuery() { return new Result($this->run()); }
	private function run() {
		$query = str_starts_with($this->head, 'SELECT');
		$statement = $this->pdo->prepare($this->head . $this->table . ($this->set ? ' SET ' . implode(',', $this->set) : '')
			. ' WHERE ' . implode(' AND ', $this->where) . $this->group . ($this->order ? ' ORDER BY ' . implode(',', $this->order) : '')
			. ($query ? " LIMIT $this->limit OFFSET $this->offset" : ''));
		foreach ($this->params as $name => $value) {
			$statement->bindValue($name, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
		}
		$statement->execute();
		return $statement;
	}
}
class Result {
	public function __construct(private \PDOStatement $rows) {}
	public function fetchAssociative() { return $this->rows->fetch(\PDO::FETCH_ASSOC); }
	public function fetchAllAssociative() { return $this->rows->fetchAll(\PDO::FETCH_ASSOC); }
	public function fetchFirstColumn() { return $this->rows->fetchAll(\PDO::FETCH_COLUMN); }
	public function fetchOne() { return $this->rows->fetchColumn(); }
}
class IDBConnection {
	public \PDO $pdo;
	public function __construct() {
		$this->pdo = new \PDO('sqlite::memory:');
		$this->pdo->exec('PRAGMA case_sensitive_like = 1');
		$this->pdo->exec("CREATE TABLE filing_documents (id INTEGER PRIMARY KEY, user_id TEXT, file_id INTEGER, revision TEXT DEFAULT '', state TEXT DEFAULT 'pending',
			body TEXT, metadata TEXT, overrides TEXT, due INTEGER DEFAULT 0, folder TEXT DEFAULT '', name TEXT DEFAULT '', sender TEXT DEFAULT '', kind TEXT DEFAULT '',
			doc_date TEXT DEFAULT '', tags TEXT, terms TEXT, digest TEXT, twin TEXT, again INTEGER DEFAULT 0, UNIQUE (user_id, file_id))");
	}
	public function getQueryBuilder() { return new Builder($this->pdo); }
	public function escapeLikeParameter($value) { return addcslashes($value, '\\_%'); }
	public function beginTransaction() { $this->pdo->beginTransaction(); }
	public function commit() { $this->pdo->commit(); }
	public function rollBack() { $this->pdo->rollBack(); }
	public function insertIgnoreConflict($table, $values) {
		$statement = $this->pdo->prepare("INSERT OR IGNORE INTO $table (" . implode(',', array_keys($values)) . ') VALUES (' . implode(',', array_fill(0, count($values), '?')) . ')');
		$statement->execute(array_values($values));
		return $statement->rowCount();
	}
}
class IConfig {
	public array $values = [];
	public function getUserValue($uid, $app, $key, $default = '') { return $this->values[$uid] ?? $default; }
	public function setUserValue($uid, $app, $key, $value) { $this->values[$uid] = $value; }
}

namespace OCP\Config;
class IUserConfig { public function clearCache($uid) {} }

namespace OCP\Lock;
class LockedException extends \Exception {}
class ILockingProvider {
	public const LOCK_EXCLUSIVE = 1;
	public bool $held = false;
	public function acquireLock($key) { if (strlen($key) > 64) { throw new \RuntimeException('Lock key too long'); } if ($this->held) { throw new \RuntimeException('Locked'); } $this->held = true; }
	public function releaseLock() { $this->held = false; }
}

namespace Psr\Log;
class LoggerInterface {
	public array $warnings = [];
	public function warning($text, $context) { $this->warnings[] = $context['exception']; }
}

namespace OCP\Files;
interface FileInfo { public const TYPE_FOLDER = 'dir'; }
abstract class Node {
	public static array $all = [];
	private static int $last = 0;
	public int $id;
	public string $etag;
	public bool $shared = false;
	public function __construct(public string $name, public ?Folder $parent) {
		self::$all[$this->id = ++self::$last] = $this;
		$this->etag = 'etag' . $this->id;
	}
	public function getId() { return $this->id; }
	public function getName() { return $this->name; }
	public function getEtag() { return $this->etag; }
	public function getParent() { return $this->parent; }
	public function getPath() { return $this->parent ? $this->parent->getPath() . '/' . $this->name : $this->name; }
	public function getType() { return $this instanceof Folder ? FileInfo::TYPE_FOLDER : 'file'; }
	public function isReadable() { return true; }
	public function private() { return !$this->shared && (!$this->parent || $this->parent->private()); }
}
class File extends Node {
	public static int $opened = 0;
	public ?string $content = null;
	public function content() { return $this->content ?? 'content of ' . $this->id; }
	public function getSize() { return strlen($this->content()); }
	public function getMTime() { return 1700000000; }
	public function fopen($mode) {
		self::$opened++;
		$stream = fopen('php://memory', 'w+');
		fwrite($stream, $this->content());
		rewind($stream);
		return $stream;
	}
}
class Folder extends Node {
	public function getRelativePath($path) { return substr($path, strlen($this->getPath())); }
	public function getDirectoryListing() { return array_values(array_filter(self::$all, fn ($node) => $node->parent === $this)); }
	public function getFirstNodeById($id) {
		$node = self::$all[$id] ?? null;
		return $node && str_starts_with($node->getPath() . '/', $this->getPath() . '/') ? $node : null;
	}
}
class IRootFolder {
	public function __construct(private Folder $home) {}
	public function getUserFolder($uid) { return $this->home; }
}

namespace OCP\EventDispatcher;
class Event {}
interface IEventListener {}

namespace OCP\Files\Events\Node;
abstract class AbstractNodeEvent extends \OCP\EventDispatcher\Event {
	public function __construct(private $node) {}
	public function getNode() { return $this->node; }
}
class NodeCreatedEvent extends AbstractNodeEvent {}
class NodeWrittenEvent extends AbstractNodeEvent {}
class NodeDeletedEvent extends AbstractNodeEvent {}
class NodeRenamedEvent extends \OCP\EventDispatcher\Event {
	public function __construct(private $source, private $target) {}
	public function getSource() { return $this->source; }
	public function getTarget() { return $this->target; }
}

namespace OCP\Share\Events;
class ShareCreatedEvent extends \OCP\EventDispatcher\Event {
	public function __construct(private $node) {}
	public function getShare() { return $this; }
	public function getNode() { return $this->node; }
}
class ShareDeletedEvent extends ShareCreatedEvent {}

namespace OCP\SystemTag;
class TagAssignedEvent extends \OCP\EventDispatcher\Event {
	public function __construct(private array $ids) {}
	public function getObjectType() { return 'files'; }
	public function getObjectIds() { return $this->ids; }
}
class TagUnassignedEvent extends TagAssignedEvent {}

namespace OCA\Filing\Service;
class Filer { public function privateNode($node, $home, $uid) { return $node->private(); } }
class Tags {
	public array $files = [];
	public array $labels = [];
	public ?\Closure $during = null;
	public function assigned($ids) {
		if ($this->during) {
			($this->during)();
		}
		return array_intersect_key($this->files, array_flip($ids));
	}
	public function names($uid, $ids) { return array_intersect_key($this->labels, array_flip($ids)); }
	public function visible($uid, $id) { return array_values($this->names($uid, $this->files[$id] ?? [])); }
}
class Extractor {
	public array $texts = [];
	public array $reads = [];
	public ?\Closure $during = null;
	public function read($file) {
		$this->reads[] = $file->getName();
		if ($file->getName() === 'broken.pdf') {
			throw new \RuntimeException('Storage failure');
		}
		if ($this->during) {
			($this->during)($file);
		}
		return isset($this->texts[$file->getName()]) ? ['text' => $this->texts[$file->getName()], 'ocr' => false, 'complete' => !str_starts_with($this->texts[$file->getName()], 'Partial')] : null;
	}
}

namespace Test;

use OCA\Filing\Listener\LibraryChange;
use OCA\Filing\Service\Extractor;
use OCA\Filing\Service\Filer;
use OCA\Filing\Service\Library;
use OCA\Filing\Service\Tags;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\SystemTag\TagAssignedEvent;

foreach (['Service/Library', 'Service/Naming', 'Listener/LibraryChange'] as $file) {
	require_once __DIR__ . '/../lib/' . $file . '.php';
}

function same(mixed $actual, mixed $expected, string $message): void {
	if ($actual !== $expected) {
		throw new \RuntimeException($message . ': ' . json_encode($actual) . ' instead of ' . json_encode($expected));
	}
}

foreach ([
	[['/Bills'], '/Bills/a.pdf', false, true],
	[['/Bills'], '/Bills/2026/a.pdf', false, false],
	[['/Bills'], '/Bills/2026/a.pdf', true, true],
	[['/Bills', '/Bills/2026'], '/Bills/2026/a.pdf', false, true],
	[['/Bills'], '/Bills2/a.pdf', true, false],
	[[null], '/Bills/a.pdf', true, false],
	[['/'], '/.trash/a.pdf', true, false],
	[['/'], '/a.pdf', false, true],
	[[], '/a.pdf', true, false],
] as [$roots, $path, $recursive, $expected]) {
	same(Library::contains($roots, $path, $recursive), $expected, 'Scope mismatch for ' . $path);
}
if (!Library::validChanges(['sender' => 'Acme']) || Library::validChanges(['path' => '/test'])
	|| Library::validChanges(['sender' => []]) || Library::validChanges(['amount' => str_repeat('a', 161)])) {
	throw new \RuntimeException('Invalid metadata validation');
}

$home = new Folder('/alice/files', null);
$db = new \OCP\IDBConnection();
$config = new \OCP\IConfig();
$tags = new Tags();
$extractor = new Extractor();
$locks = new \OCP\Lock\ILockingProvider();
$logger = new \Psr\Log\LoggerInterface();
$library = new Library($db, new \OCP\Files\IRootFolder($home), $config, new \OCP\Config\IUserConfig(), new Filer(), $extractor, $tags, $locks, $logger);
$listener = new LibraryChange($library, $logger);
$list = fn (array $filters = [], bool $oldest = false, int $offset = 0) => $library->run('alice', 'list', filters: $filters, oldest: $oldest, offset: $offset);
$names = fn (array $filters = [], bool $oldest = true) => array_map(fn ($doc) => basename($doc['path']), $list($filters, $oldest)['documents']);
$detail = fn (Node $node) => $library->run('alice', 'detail', $node->id)['documents'][0] ?? null;
$sql = fn (string $query) => $db->pdo->query($query)->fetchColumn();
$work = function (bool $reconcile = false) use ($library, $extractor): array {
	$extractor->reads = [];
	$library->work('alice', 60, $reconcile);
	return $extractor->reads;
};
$move = function (Node $node, Folder $target, string $name) use ($listener): void {
	$source = new File($node->getPath(), null);
	[$node->parent, $node->name] = [$target, $name];
	$listener->handle(new NodeRenamedEvent($source, $node));
};

$bills = new Folder('Bills', $home);
$year = new Folder('2026', $bills);
$other = new Folder('Private', $home);
$files = [];
for ($i = 0; $i < 120; $i++) {
	$files[$i] = new File(sprintf('doc%03d.pdf', $i), $i < 60 ? $bills : $year);
	$extractor->texts[$files[$i]->name] = sprintf("Acme\nInvoice number: R-%d\n%04d-%02d-01", $i, 2020 + $i % 5, 1 + $i % 12);
}
new File('.hidden.pdf', $bills);
new File('notes.txt', $bills);

// A user without a library is ignored.
$listener->handle(new NodeCreatedEvent($files[0]));
same((int)$sql('SELECT COUNT(*) FROM filing_documents'), 0, 'Queued without a library');

// Overlapping roots share one entry, and every document is read once.
$library->run('alice', 'add', $bills->id);
$library->run('alice', 'add', $year->id);
same(count($work()), 120, 'First run');
same([(int)$sql('SELECT COUNT(*) FROM filing_documents'), $list()['pending']], [122, 0], 'Index size');

// Paging returns each document once, in date order.
$seen = [];
$offset = 0;
$pages = [];
do {
	$page = $list([], true, $offset);
	$pages[] = count($page['documents']);
	array_push($seen, ...$page['documents']);
	same($page['total'], 120, 'Total');
} while (($offset = $page['next']) !== null);
same($pages, [50, 50, 20], 'Page sizes');
same(count(array_unique(array_column($seen, 'id'))), 120, 'Unique documents');
$dates = array_column($seen, 'date');
$sorted = $dates;
sort($sorted);
same($dates, $sorted, 'Order');
same($list()['documents'][0]['date'], end($sorted), 'Newest first');
if (isset($seen[0]['text'])) {
	throw new \RuntimeException('Text in a list');
}

// Edited values win in filters, sorting, search and options. Stale edits are rejected.
$doc = $files[3];
same($library->run('alice', 'edit', $doc->id, ['sender' => 'X'], 'old'), ['error' => true], 'Stale edit');
$library->run('alice', 'edit', $doc->id, ['sender' => 'Überland 100%_x', 'kind' => 'Contract', 'date' => '1999-05-04', 'number' => 'KEY-9'], $doc->etag);
same($names(['kind' => 'Contract']), ['doc003.pdf'], 'Edited type');
same($names(['sender' => 'Überland 100%_x', 'date' => '1999']), ['doc003.pdf'], 'Edited sender and year');
same($names(['date' => '1999-05']), ['doc003.pdf'], 'Edited month');
same($names()[0], 'doc003.pdf', 'Edited date sorts first');
same($names(['search' => 'key-9']), ['doc003.pdf'], 'Edited reference in search');
same(count($names(['sender' => 'Acme'])), 50, 'First page of the detected sender');
same($list(['sender' => 'Acme'])['total'], 119, 'Detected sender without the edited document');
$options = $library->run('alice', 'options')['options'];
same([$options['sender'], $options['kind'], $options['date'][0], $options['folder']],
	[['Acme', 'Überland 100%_x'], ['Contract', 'Invoice'], '1999-05', ['/Bills', '/Bills/2026']], 'Options');
$library->run('alice', 'edit', $files[4]->id, ['sender' => ''], $files[4]->etag);
same($list(['sender' => 'Acme'])['total'], 118, 'Cleared sender');

// Wildcards in input are literal, and case folding covers more than ASCII.
same($names(['search' => '100%_X']), ['doc003.pdf'], 'Escaped search');
same($names(['search' => '%']), ['doc003.pdf'], 'Percent sign');
same($names(['search' => '1__%x']), [], 'Underscore');
same($names(['date' => '%']), [], 'Date wildcard');
same($names(['search' => 'überland']), ['doc003.pdf'], 'Case folding');
same([$list(['folder' => '/Bills/2026', 'search' => 'DOC07'])['total'], $names(['folder' => '/Bills', 'search' => 'DOC07'])], [10, []], 'Folder and name');

// Settings changes take the lock. Reading and indexing do not wait for it.
$locks->held = true;
same([$list()['total'], $library->run('alice', 'step')['pending']], [120, 0], 'Read while locked');
$locks->held = false;

// Tags are filtered by the names the user can see right now.
[$tags->labels, $tags->files] = [[7 => 'Tax', 17 => 'Later'], [$files[5]->id => ['7', '99'], $files[6]->id => ['17']]];
$listener->handle(new TagAssignedEvent([(string)$files[5]->id, (string)$files[6]->id]));
same($work(), [], 'Tags need no reading');
same([$names(['tags' => 'Tax']), $names(['search' => 'TAX']), $detail($files[5])['tags']], [['doc005.pdf'], ['doc005.pdf'], ['Tax']], 'Tag');
$tags->labels = [7 => 'Taxes'];
same([$names(['tags' => 'Tax']), $names(['tags' => 'Taxes']), $names(['tags' => 'Later']), $library->run('alice', 'options')['options']['tags']],
	[[], ['doc005.pdf'], [], ['Taxes']], 'Renamed and hidden tag');

// New and changed files are queued one by one. Others are ignored.
$new = new File('new.pdf', $year);
$extractor->texts['new.pdf'] = "Nordlicht\nReceipt";
$listener->handle(new NodeCreatedEvent($new));
$listener->handle(new NodeWrittenEvent($new));
foreach ([[$year, 'text.txt'], [$year, '.new.pdf'], [$other, 'outside.pdf']] as [$parent, $name]) {
	$listener->handle(new NodeCreatedEvent(new File($name, $parent)));
}
same($list()['pending'], 1, 'Only the new file is queued');
same($names(['search' => 'new.pdf']), ['new.pdf'], 'Found by name before it is read');
same($work(), ['new.pdf'], 'Only the new file');
$new->etag = 'changed';
$extractor->texts['new.pdf'] = "Südwind\nContract";
$listener->handle(new NodeWrittenEvent($new));
same([$detail($new)['text'], $detail($new)['sender'] ?? null], ['', null], 'Outdated text');
foreach (['partial' => "Partial Südwind\nContract", 'ready' => "Südwind\nContract"] as $state => $text) {
	$new->etag = 'changed-' . $state;
	$extractor->texts['new.pdf'] = $text;
	$listener->handle(new NodeWrittenEvent($new));
	same([$work(), $db->pdo->query('SELECT state FROM filing_documents WHERE file_id = ' . $new->id)->fetchColumn(), $names(['search' => 'südwind'])],
		[['new.pdf'], $state, ['new.pdf']], 'Text with missing pages is searchable and marked');
}
same($detail($new)['sender'], 'Südwind', 'Changed file');

// Moving a folder keeps text and edits of everything below it, without reading files again.
$library->run('alice', 'edit', $new->id, ['amount' => '12'], $new->etag);
$before = $list()['total'];
$move($year, $bills, 'Arch_ive');
same($list()['pending'], 62, 'Queued descendants');
same($work(), [], 'Moved folder is not read again');
same([$list()['total'], $list(['folder' => '/Bills/2026'])['total'], $list(['folder' => '/Bills/Arch_ive'])['total']], [$before, 0, 61], 'Moved folder');
same([$detail($new)['path'], $detail($new)['amount']], ['/Bills/Arch_ive/new.pdf', '12'], 'Edits survive a move');
same($names(['search' => 'arch_ive/new']), ['new.pdf'], 'Search by new path');

// Moving a folder leaves similar names alone.
$similar = new Folder('ArchXive', $bills);
$deep = new Folder('Deep', $similar);
$listener->handle(new NodeCreatedEvent($similar));
new File('similar.pdf', $deep);
$extractor->texts['similar.pdf'] = 'Similar';
same([$work(), $list()['pending']], [['similar.pdf'], 0], 'Similar folder');
$move($year, $bills, 'Moved');
same($list()['pending'], 62, 'Similar folder is not queued');
$move($year, $bills, 'Arch_ive');
$work();

// The nested root keeps its folder in the library wherever it goes.
$sub = new Folder('Sub', $bills);
$inner = new File('inner.pdf', $sub);
$listener->handle(new NodeCreatedEvent($sub));
$work();
same($detail($inner)['path'], '/Bills/Sub/inner.pdf', 'New folder is listed');
$move($sub, $other, 'Sub');
same($detail($inner), null, 'Moved out');
same(in_array('inner.pdf', $names(['search' => 'inner']), true), false, 'Moved out of the list');
$work();
same((int)$sql("SELECT COUNT(*) FROM filing_documents WHERE file_id IN ($sub->id, $inner->id)"), 0, 'Moved out of the index');
$move($sub, $bills, 'Sub');
same([$work(), $names(['search' => 'inner'])], [['inner.pdf'], ['inner.pdf']], 'Moved in with its descendants');

// Documents that stop being private leave every answer. The next run removes their rows.
$files[7]->shared = true;
same([$detail($files[7]), $names(['search' => 'doc007']), $list(['search' => 'doc007'])['total']], [null, [], 0], 'Shared document');
$sub->shared = true;
$listener->handle(new ShareCreatedEvent($sub));
$work();
same((int)$sql("SELECT COUNT(*) FROM filing_documents WHERE file_id IN ($sub->id, $inner->id, {$files[7]->id})"), 0, 'Shared folder and missed share');
$sub->shared = $files[7]->shared = false;
$listener->handle(new ShareDeletedEvent($sub));
$listener->handle(new ShareDeletedEvent($files[7]));
same([$work(), $names(['search' => 'inner'])], [['doc007.pdf', 'inner.pdf'], ['inner.pdf']], 'Private again');

// Deleted folders take their rows with them.
unset(Node::$all[$sub->id], Node::$all[$inner->id]);
$listener->handle(new NodeDeletedEvent($sub));
$work();
same((int)$sql("SELECT COUNT(*) FROM filing_documents WHERE file_id IN ($sub->id, $inner->id)"), 0, 'Deleted folder');

// A broken file is retried later and does not hold up the queue.
$broken = new File('broken.pdf', $bills);
$behind = new File('behind.pdf', $bills);
$listener->handle(new NodeCreatedEvent($broken));
$listener->handle(new NodeCreatedEvent($behind));
same($work(), ['broken.pdf', 'behind.pdf'], 'Queue behind a broken file');
same([count($logger->warnings), $work(), $list()['pending']], [1, [], 0], 'Broken file waits');
$db->pdo->exec("UPDATE filing_documents SET due = 1 WHERE file_id = $broken->id");
same($work(), [], 'Not queued');
$behind->etag = 'changed';
$listener->handle(new NodeWrittenEvent($behind));
same($work(true), ['behind.pdf', 'broken.pdf'], 'Cron reads queued files first, then tries again');

// A change during a slow read wins over the result of that read.
$files[8]->etag = 'second';
$listener->handle(new NodeWrittenEvent($files[8]));
$extractor->during = function (File $file) use ($extractor, $listener): void {
	$extractor->during = null;
	$file->etag = 'third';
	$listener->handle(new NodeWrittenEvent($file));
};
same($work(), ['doc008.pdf', 'doc008.pdf'], 'Changed while reading');
$files[8]->etag = 'fourth';
$listener->handle(new NodeWrittenEvent($files[8]));
$extractor->during = function (File $file) use ($extractor, $library): void {
	$extractor->during = null;
	$library->run('alice', 'edit', $file->id, ['sender' => 'Edited meanwhile'], 'fourth');
};
$work();
same($names(['sender' => 'Edited meanwhile']), ['doc008.pdf'], 'Edited while reading');

$files[8]->etag = 'fifth';
$listener->handle(new NodeWrittenEvent($files[8]));
$tags->during = function () use ($tags, $library, $files): void {
	$tags->during = null;
	$library->run('alice', 'edit', $files[8]->id, ['sender' => 'Edited at the last moment'], 'fifth');
};
$work();
same($names(['sender' => 'Edited at the last moment']), ['doc008.pdf'], 'Edited just before the result is stored');

// Missed events are recovered by the periodic check, or as soon as a page shows the document.
$missed = new File('missed.pdf', $bills);
unset(Node::$all[$files[9]->id]);
same($work(true), [], 'Nothing due yet');
$db->pdo->exec('UPDATE filing_documents SET due = 1 WHERE due > 0 AND file_id <> ' . $broken->id);
same([in_array('missed.pdf', $work(true), true), $extractor->reads[0]], [true, 'missed.pdf'], 'Missed file');
same((int)$sql("SELECT COUNT(*) FROM filing_documents WHERE file_id = {$files[9]->id}"), 0, 'Missed deletion');
$files[10]->etag = 'silent';
$names(['search' => 'doc010']);
same($work(), ['doc010.pdf'], 'Outdated document on a page');

// Rows from before the migration have no path. They are completed without reading the files.
$db->pdo->exec("UPDATE filing_documents SET due = 0, folder = '', name = '', sender = '', kind = '', doc_date = '', terms = NULL, tags = NULL WHERE state <> 'pending'");
same($work(), [], 'Migration reads nothing');
same([$names(['search' => 'key-9']), $detail($new)['amount']], [['doc003.pdf'], '12'], 'Migration keeps edits');

// Rescan retries unreadable files only.
same($library->run('alice', 'rescan')['failed'], 0, 'Retried');
same($work(), ['broken.pdf', 'behind.pdf', 'missed.pdf'], 'Rescan');

// While paused, existing results stay listed after the migration and after a move. New content waits.
unset(Node::$all[$broken->id]);
$listener->handle(new NodeDeletedEvent($broken));
$work();
$library->run('alice', 'pause');
$before = $list()['total'];
$db->pdo->exec("UPDATE filing_documents SET due = 0, folder = '', name = '', terms = NULL");
same([$work(true), $list()['total']], [[], $before], 'Migration while paused');
$move($bills, $home, 'Renamed');
same([$work(true), $list()['total']], [[], $before], 'Moved while paused');
$move($bills, $home, 'Bills');
$work();
$library->run('alice', 'resume');
$work();

// An edit during the first read must not postpone the document, even if it is not on the first page.
$slow = new File('slow.pdf', $bills);
$extractor->texts['slow.pdf'] = 'Undated letter';
$listener->handle(new NodeCreatedEvent($slow));
$extractor->during = function (File $file) use ($extractor, $library): void {
	$extractor->during = null;
	$library->run('alice', 'edit', $file->id, ['amount' => '5'], $file->etag);
};
$work();
same([$detail($slow)['text'], $detail($slow)['amount']], ['Undated letter', '5'], 'Edited during the first read');
same(in_array('slow.pdf', $names([], false), true), false, 'Not on the first page');
unset(Node::$all[$slow->id]);
$listener->handle(new NodeDeletedEvent($slow));
$work();

// Duplicates are found across folders. Identical content and matching metadata stay distinct.
$copy = function (string $name, Folder $parent, ?string $content, string $text) use ($extractor, $listener): File {
	$file = new File($name, $parent);
	$file->content = $content;
	$extractor->texts[$name] = $text;
	$listener->handle(new NodeCreatedEvent($file));
	return $file;
};
$marks = fn () => array_column(array_map(fn ($doc) => [basename($doc['path']), $doc['duplicate']], $list(['duplicates' => '1'], true)['documents']), 1, 0);
$copies = fn (Node $node) => array_column(array_map(fn ($doc) => [basename($doc['path']), $doc['duplicate']],
	$library->run('alice', 'detail', $node->id)['copies'] ?? []), 1, 0);
$work();
same([$marks(), $list(['duplicates' => '1'])['total']], [[], null], 'No duplicates');
$first = $copy('first.pdf', $bills, 'same bytes', "Solar\nInvoice number: A-12");
$second = $copy('second.pdf', $year, 'same bytes', "Solar\nInvoice number: A-12");
$scan = $copy('scan.pdf', $year, 'other bytes', "SOLAR\nInvoice number: a-12");
// Neither an empty file nor an empty sender or number is a match.
$copy('empty1.pdf', $bills, '', "Solar\nNo number");
$copy('empty2.pdf', $bills, '', "Solar\nNo number");
$library->run('alice', 'edit', $files[20]->id, ['sender' => ' ', 'number' => 'A-12'], $files[20]->etag);
$library->run('alice', 'edit', $files[21]->id, ['sender' => ' ', 'number' => 'A-12'], $files[21]->etag);
$work();
$found = $marks();
ksort($found);
same($found, ['first.pdf' => 'exact', 'scan.pdf' => 'possible', 'second.pdf' => 'exact'], 'Duplicates in the library');
same([$copies($first), $copies($scan), $copies($files[0])], [['second.pdf' => 'exact', 'scan.pdf' => 'possible'], ['first.pdf' => 'possible', 'second.pdf' => 'possible'], []], 'Copies');
same(array_filter(array_column($list(['search' => 'scan.pdf'])['documents'], 'duplicate')), ['possible'], 'Mark without the filter');
same($names(['duplicates' => '1', 'folder' => '/Bills']), ['first.pdf'], 'A copy outside the other filters counts');

// Edited values decide, in both directions.
$library->run('alice', 'edit', $scan->id, ['number' => 'B-1'], $scan->etag);
same([$copies($scan), isset($marks()['scan.pdf'])], [[], false], 'Edited out of the group');
$library->run('alice', 'edit', $files[22]->id, ['sender' => 'solar', 'number' => 'b-1'], $files[22]->etag);
same($copies($scan), ['doc022.pdf' => 'possible'], 'Edited into a group');
$work();

// Nothing hints at a copy that is not accessible anymore, even before the next run.
$second->shared = true;
same([$copies($first), $marks()['first.pdf'] ?? null], [[], null], 'Shared copy');
same($list(['search' => 'first.pdf'])['documents'][0]['duplicate'], null, 'No mark without a visible copy');
same($list()['pending'], 1, 'The hidden copy is queued');
$work();
same($sql("SELECT COUNT(*) FROM filing_documents WHERE file_id = $second->id"), 0, 'Hidden copy leaves the index');
$second->shared = false;
$listener->handle(new ShareDeletedEvent($second));
$work();
same($copies($first), ['second.pdf' => 'exact'], 'Copy is private again');

// An edited file leaves the group at once, and joins another after it is read.
$second->content = 'other bytes';
$second->etag = 'edited';
$extractor->texts['second.pdf'] = 'Solar';
$listener->handle(new NodeWrittenEvent($second));
same([$copies($first), $copies($second)], [[], []], 'Edited copy before it is read');
$work();
same([$copies($first), $copies($second)], [[], ['scan.pdf' => 'exact']], 'Edited copy');
// Two writes within a second can share a revision.
$second->content = 'yet another';
$listener->handle(new NodeWrittenEvent($second));
$work();
same($copies($second), [], 'Written again with the same revision');
$second->content = 'other bytes';
$listener->handle(new NodeWrittenEvent($second));
$move($second, $bills, 'moved.pdf');
$work();
same($copies($scan), ['moved.pdf' => 'exact', 'doc022.pdf' => 'possible'], 'Moved copy');
unset(Node::$all[$second->id]);
$listener->handle(new NodeDeletedEvent($second));
same($copies($scan), ['doc022.pdf' => 'possible'], 'Deleted copy');
$work();

// Rows from before the migration are hashed without extracting text again. That waits while paused.
$library->run('alice', 'edit', $scan->id, ['number' => 'A-12'], $scan->etag);
$library->run('alice', 'pause');
$db->pdo->exec("UPDATE filing_documents SET due = 0, digest = NULL, twin = NULL WHERE state <> 'folder'");
File::$opened = 0;
same([$work(), File::$opened, $list()['pending'], $copies($first)], [[], 0, 0, ['scan.pdf' => 'possible']], 'Paused');
$library->run('alice', 'resume');
same([$work(), File::$opened > 100, $copies($first), $detail($scan)['number']], [[], true, ['scan.pdf' => 'possible'], 'A-12'], 'Hashed after resuming');
same((int)$sql("SELECT COUNT(*) FROM filing_documents WHERE digest IS NULL AND state <> 'folder'"), 2, 'Only empty files have no digest');
File::$opened = 0;
$library->run('alice', 'rescan');
$work();
same(File::$opened, 2, 'Only the retried documents are read again');

// Reading again with less time must not shorten what is there.
$reread = function (string $state, string $body, string $text) use ($db, $extractor, $scan, $work, $sql): array {
	$db->pdo->prepare('UPDATE filing_documents SET state = ?, body = ?, again = 1, due = 1 WHERE file_id = ?')->execute([$state, $body, $scan->id]);
	$known = $extractor->texts['scan.pdf'];
	$extractor->texts['scan.pdf'] = $text;
	$work(true);
	$extractor->texts['scan.pdf'] = $known;
	return [$sql("SELECT state FROM filing_documents WHERE file_id = $scan->id"), $sql("SELECT body FROM filing_documents WHERE file_id = $scan->id")];
};
[$state, $body] = [$sql("SELECT state FROM filing_documents WHERE file_id = $scan->id"), $sql("SELECT body FROM filing_documents WHERE file_id = $scan->id")];
same($reread('ready', 'Whole', 'Partial but longer'), ['ready', 'Whole'], 'Complete text stays');
same($reread('partial', 'Partial of six pages', 'Partial'), ['partial', 'Partial of six pages'], 'Longer text stays');
same($reread('partial', 'Partial', 'Partial and more'), ['partial', 'Partial and more'], 'More text wins');
$db->pdo->prepare('UPDATE filing_documents SET state = ?, body = ? WHERE file_id = ?')->execute([$state, $body, $scan->id]);

// A step without time left leaves the file to cron instead of queueing it forever.
$db->pdo->exec("UPDATE filing_documents SET due = 0, digest = NULL WHERE file_id = $first->id");
(new \ReflectionMethod($library, 'index'))->invoke($library, $home, 'alice', $first->id, [$bills->id => '/Bills'], true, false, 0, time() - 1);
same([$list()['pending'], $sql("SELECT digest FROM filing_documents WHERE file_id = $first->id"), $detail($first)['text']],
	[0, null, "Solar\nInvoice number: A-12"], 'Out of time');
$work(true);
same($sql("SELECT digest FROM filing_documents WHERE file_id = $first->id"), hash('sha256', 'same bytes'), 'Cron finishes the file');

// A large group is returned in pages without a total.
$many = [];
for ($i = 0; $i < 120; $i++) {
	$many[] = $copy("many$i.pdf", $year, 'many bytes', 'Many');
}
$work();
$many[7]->shared = true;
$seen = [];
$pages = [];
$offset = 0;
do {
	$page = $library->run('alice', 'detail', $many[0]->id, offset: $offset);
	$pages[] = count($page['copies']);
	array_push($seen, ...array_column($page['copies'], 'id'));
} while (($offset = $page['next']) !== null);
same([$pages, count(array_unique($seen)), in_array($many[7]->id, $seen, true)], [[50, 50, 18], 118, false], 'Pages of copies');
$page = $list(['duplicates' => '1']);
same([count($page['documents']) >= 49, $page['total'], $page['next']], [true, null, 50], 'Page of duplicates');
// Only a limited number of inaccessible copies is checked at once. All that were checked are queued.
foreach (array_slice($many, 1) as $file) {
	$file->shared = true;
}
for ($i = 0; $i < 300; $i++) {
	$many[] = $extra = $copy("extra$i.pdf", $year, 'many bytes', 'Many');
}
$work();
foreach (array_slice($many, 1) as $file) {
	$file->shared = true;
}
$page = $library->run('alice', 'detail', $many[0]->id);
same([$page['copies'], $page['next'] !== null, $list()['pending']], [[], true, 200], 'Limited checks');
$work();
foreach ($many as $file) {
	unset(Node::$all[$file->id]);
	$listener->handle(new NodeDeletedEvent($file));
}
$work();

// Removing a folder keeps the index and edits of others, also below names with wildcard characters.
$box = new Folder('My_Box', $home);
$letter = new File('letter.pdf', new Folder('Letters', $box));
$library->run('alice', 'add', $box->id);
$library->run('alice', 'add', $other->id);
$work();
$library->run('alice', 'edit', $letter->id, ['sender' => 'Edited'], $letter->etag);
$work();
$library->run('alice', 'remove', $other->id);
same($detail($letter)['sender'] ?? null, 'Edited', 'Other folders after removal');
$library->run('alice', 'remove', $box->id);
$work();

// Deleting an account removes its rows only.
$db->insertIgnoreConflict('filing_documents', ['user_id' => 'gone', 'file_id' => 1]);
$before = (int)$sql('SELECT COUNT(*) FROM filing_documents');
$library->forget('gone');
same((int)$sql('SELECT COUNT(*) FROM filing_documents'), $before - 1, 'Deleted account');

// Pause, direct mode and removal.
$library->run('alice', 'pause');
$new->etag = 'paused';
$listener->handle(new NodeWrittenEvent($new));
$library->run('alice', 'step');
same($list()['pending'] > 0, true, 'Paused');
$library->run('alice', 'resume');
$library->run('alice', 'remove', $year->id);
$work();
$total = $list()['total'];
$library->run('alice', 'direct');
same([$list(['folder' => '/Bills/Arch_ive'])['total'], $list()['total']], [0, $total - 63], 'Direct children only');
$listener->handle(new NodeCreatedEvent(new Folder('Skipped', $bills)));
$work();
same((int)$sql("SELECT COUNT(*) FROM filing_documents WHERE state = 'folder'"), 1, 'No subfolders');
$library->run('alice', 'recursive');
$work();
same($list()['total'], $total, 'Subfolders again');
$library->run('alice', 'remove', $bills->id);
same([(int)$sql('SELECT COUNT(*) FROM filing_documents'), count($bills->getDirectoryListing()) > 60], [0, true], 'Removal keeps files');

// Removing the last folder while a worker is busy leaves nothing behind.
$db->insertIgnoreConflict('filing_documents', ['user_id' => 'alice', 'file_id' => $new->id, 'name' => 'late.pdf']);
$work();
same((int)$sql('SELECT COUNT(*) FROM filing_documents'), 0, 'Late row');

// An error never reaches the file operation.
$library->run('alice', 'add', $bills->id);
$db->pdo->exec('DROP TABLE filing_documents');
$warnings = count($logger->warnings);
$listener->handle(new NodeWrittenEvent($new));
same(count($logger->warnings), $warnings + 1, 'Contained listener failure');
