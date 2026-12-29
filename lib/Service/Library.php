<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * The due column is the work queue: 0 is queued, a time in the past is up for reconciliation.
 * A worker claims a row by moving due ahead and only stores its result while the claim is unchanged.
 * Anything that changes due in between discards that result, so workers need no lock.
 */
final class Library {
	/** Raise it when the text recognition or the detected fields change, see Reevaluation. */
	public const REVISION = 3;
	/** States of documents that were read. Partial means that text is missing, so rules cannot use it. */
	private const READ = ['ready', 'partial', 'failed'];
	private const TABLE = 'filing_documents';
	private const FILES = '/\.(pdf|png|jpe?g)$/iD';
	private const PAGE = 50;
	private const OPTIONS = 500;
	// Also the delay before a document that failed unexpectedly or killed its worker is tried again.
	private const CLAIM = 3600;
	private const DAY = 86400;
	// Inaccessible copies checked per page. The rest waits until the worker has removed them.
	private const CHECKS = 200;
	// Larger files could take a whole run on slow storage. They are not compared by content.
	private const HASH_LIMIT = 268435456;

	public function __construct(private IDBConnection $db, private IRootFolder $root, private IConfig $config, private IUserConfig $userConfig,
		private Filer $filer, private Extractor $extractor, private Tags $tags, private ILockingProvider $locks, private LoggerInterface $logger) {
	}

	private function query(string $uid, ?int $id = null): IQueryBuilder {
		$q = $this->db->getQueryBuilder();
		$q->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)));
		if ($id !== null) {
			$q->andWhere($q->expr()->eq('file_id', $q->createNamedParameter($id)));
		}
		return $q;
	}

	/** Passing $due makes the write conditional on an unchanged claim. */
	private function write(string $uid, ?int $id, array $values, ?int $due = null): bool {
		$q = $this->query($uid, $id);
		$q->update(self::TABLE);
		foreach ($values as $key => $value) {
			$q->set($key, $q->createNamedParameter($value));
		}
		if ($due !== null) {
			$q->andWhere($q->expr()->eq('due', $q->createNamedParameter($due)));
		}
		return $q->executeStatement() > 0;
	}

	private function row(string $uid, int $id): array|false {
		return $this->query($uid, $id)->select('*')->from(self::TABLE)->executeQuery()->fetchAssociative();
	}

	private function insert(string $uid, int $id, string $path, bool $folder): void {
		$this->db->insertIgnoreConflict(self::TABLE, ['user_id' => $uid, 'file_id' => $id, 'state' => $folder ? 'folder' : 'pending']
			+ self::columns($path, [], ''));
	}

	private function allowed(?Node $node, Folder $home, string $uid): bool {
		return $node && $node->isReadable() && $this->filer->privateNode($node, $home, $uid)
			&& ($node instanceof Folder || ($node instanceof File && preg_match(self::FILES, $node->getName())));
	}

	private function path(Folder $home, Node $node): string {
		return '/' . trim($home->getRelativePath($node->getPath()), '/');
	}

	public static function contains(array $roots, string $path, bool $recursive): bool {
		foreach ($roots as $root) {
			if (!$root) {
				continue;
			}
			$prefix = rtrim($root, '/') . '/';
			if ($root === $path || (str_starts_with($path, $prefix)
				&& ($recursive || !str_contains(substr($path, strlen($prefix)), '/'))
				&& !str_contains($path, '/.'))) {
				return true;
			}
		}
		return false;
	}

	private function settings(string $uid, bool $fresh = false): array {
		if ($fresh) {
			$this->userConfig->clearCache($uid);
		}
		return json_decode($this->config->getUserValue($uid, 'filing', 'library', '{}'), true)
			+ ['ids' => [], 'paused' => false, 'recursive' => true];
	}

	/** Home folder, library roots and whether subfolders count, as matching() and document() expect them. */
	public function scope(string $uid): array {
		$home = $this->root->getUserFolder($uid);
		$settings = $this->settings($uid);
		return [$home, $this->roots($home, $uid, $settings['ids']), $settings['recursive']];
	}

	private function roots(Folder $home, string $uid, array $ids): array {
		$roots = [];
		foreach ($ids as $id) {
			$folder = $home->getFirstNodeById($id);
			$roots[$id] = $folder instanceof Folder && $this->allowed($folder, $home, $uid) ? $this->path($home, $folder) : null;
		}
		return $roots;
	}

	/** Searchable values of a row. User overrides replace the detected metadata, also when they are empty. */
	private static function columns(string $path, array $fields, string $text): array {
		$cut = strrpos($path, '/');
		$twin = array_map(fn ($key) => mb_strtolower(trim($fields[$key] ?? '')), ['sender', 'number']);
		return [
			'folder' => substr($path, 0, $cut) ?: '/',
			'name' => substr($path, $cut + 1),
			'sender' => $fields['sender'] ?? '',
			'kind' => $fields['kind'] ?? '',
			'doc_date' => $fields['date'] ?? '',
			// Lower case is stored because SQLite only folds ASCII letters.
			'terms' => mb_strtolower(implode(' ', [$path, $fields['sender'] ?? '', $fields['number'] ?? '', $text])),
			'twin' => in_array('', $twin, true) ? null : hash('sha256', json_encode($twin, JSON_THROW_ON_ERROR)),
		];
	}

	private static function decode(?string $json): array {
		return json_decode($json ?? '', true) ?? [];
	}

	public function run(string $uid, string $action, int $id = 0, array $changes = [], string $revision = '',
		array $filters = [], bool $oldest = false, int $offset = 0): array {
		if ($action === 'step') {
			$this->work($uid, 5);
		} elseif (!in_array($action, ['list', 'options', 'detail'], true)) {
			// Only short setting and metadata changes are serialized. Reads and indexing never wait here.
			$key = 'filing/' . md5('index/' . $uid);
			$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
			try {
				if (!$this->change($uid, $action, $id, $changes, $revision)) {
					return ['error' => true];
				}
			} finally {
				$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
			}
		}
		$home = $this->root->getUserFolder($uid);
		$settings = $this->settings($uid);
		$roots = $this->roots($home, $uid, $settings['ids']);
		if ($action === 'detail') {
			$row = $this->row($uid, $id);
			$doc = $row ? $this->document($home, $uid, $roots, $settings['recursive'], $row) : null;
			return $doc ? ['documents' => [$doc + [
				'text' => $doc['revision'] === $row['revision'] ? (string)$row['body'] : '',
				'tags' => $this->tags->visible($uid, $id),
			]]] + $this->copies($home, $uid, $roots, $settings['recursive'], $row, $doc['revision'], max(0, $offset)) : ['documents' => []];
		}
		if ($action === 'options') {
			return ['options' => $this->options($uid, $roots, $settings['recursive'])];
		}
		$response = ['roots' => (object)$roots, 'paused' => $settings['paused'], 'recursive' => $settings['recursive'],
			'pending' => $this->count($uid, 'due', '0'), 'failed' => $this->count($uid, 'state', 'failed')];
		return $action === 'step' ? $response
			: $response + $this->page($home, $uid, $roots, $settings['recursive'], $filters, $oldest, max(0, $offset));
	}

	public function used(string $uid): bool {
		return (bool)$this->settings($uid)['ids'];
	}

	/** One page of the list for a search term, without the counters. Counting would double the cost of every search. */
	public function search(string $uid, string $term, int $offset, int $limit): array {
		$home = $this->root->getUserFolder($uid);
		$settings = $this->settings($uid);
		return $this->page($home, $uid, $this->roots($home, $uid, $settings['ids']), $settings['recursive'], ['search' => $term], false, $offset, $limit);
	}

	private function change(string $uid, string $action, int $id, array $changes, string $revision): bool {
		$home = $this->root->getUserFolder($uid);
		$settings = $this->settings($uid, true);
		if ($action === 'edit') {
			$roots = $this->roots($home, $uid, $settings['ids']);
			$row = $this->row($uid, $id);
			$doc = $row ? $this->document($home, $uid, $roots, $settings['recursive'], $row) : null;
			if (!$doc || $doc['revision'] !== $revision || !self::validChanges($changes)) {
				return false;
			}
			$overrides = $changes + self::decode($row['overrides']);
			return $this->write($uid, $id, self::columns($doc['path'], $overrides + self::decode($row['metadata']), (string)$row['body']) + [
				'overrides' => json_encode($overrides, JSON_THROW_ON_ERROR),
				// Discards the result of a worker that started with the previous overrides and queues the row again.
				'due' => 0,
			]);
		}
		if ($action === 'add') {
			$folder = $home->getFirstNodeById($id);
			if (!$folder instanceof Folder || !$this->allowed($folder, $home, $uid) || count($settings['ids']) >= 20) {
				return false;
			}
			$settings['ids'] = array_values(array_unique([...$settings['ids'], $id]));
		} elseif ($action === 'remove') {
			$settings['ids'] = array_values(array_diff($settings['ids'], [$id]));
		} elseif ($action === 'pause' || $action === 'resume') {
			$settings['paused'] = $action === 'pause';
		} elseif ($action === 'recursive' || $action === 'direct') {
			$settings['recursive'] = $action === 'recursive';
		}
		$this->config->setUserValue($uid, 'filing', 'library', json_encode($settings, JSON_THROW_ON_ERROR));
		$roots = $this->roots($home, $uid, $settings['ids']);
		if ($action === 'remove' || $action === 'direct') {
			$this->purge($uid, $roots, $settings['recursive']);
		}
		if ($action === 'add' || $action === 'rescan') {
			foreach (array_filter($roots) as $rootId => $path) {
				$this->insert($uid, $rootId, $path, true);
			}
		}
		if ($action === 'resume') {
			// Hashing waited, because it reads the files.
			$q = $this->query($uid);
			$q->andWhere($q->expr()->isNull('digest'))->andWhere($q->expr()->neq('state', $q->createNamedParameter('folder')))
				->update(self::TABLE)->set('due', $q->createNamedParameter(0))->executeStatement();
		}
		if ($action === 'rescan') {
			$q = $this->query($uid);
			$q->andWhere($q->expr()->eq('state', $q->createNamedParameter('failed')))->update(self::TABLE)
				->set('state', $q->createNamedParameter('pending'))->executeStatement();
			$this->write($uid, null, ['due' => 0]);
		} elseif ($action !== 'pause' && $action !== 'resume') {
			$q = $this->query($uid);
			$q->andWhere($q->expr()->eq('state', $q->createNamedParameter('folder')))->update(self::TABLE)
				->set('due', $q->createNamedParameter(0))->executeStatement();
		}
		return true;
	}

	/** Deletes index rows outside the remaining roots. Files stay untouched. */
	private function purge(string $uid, array $roots, bool $recursive): void {
		$q = $this->query($uid);
		$q->delete(self::TABLE);
		if ($roots) {
			// A queued row may have moved into another root. Leave edited ones to the worker, which checks the real path.
			$q->andWhere($q->expr()->orX($q->expr()->neq('due', $q->createNamedParameter(0)), $q->expr()->isNull('overrides')))
				->andWhere($q->expr()->notIn('file_id', $q->createNamedParameter(array_keys($roots), IQueryBuilder::PARAM_INT_ARRAY)));
			$outside = [];
			foreach (array_filter($roots) as $path) {
				$outside[] = $q->expr()->neq('folder', $q->createNamedParameter($path));
				if ($recursive) {
					// Not notLike, which ignores escaped characters on SQLite.
					$outside[] = 'NOT (' . $q->expr()->like('folder', $q->createNamedParameter($this->below($path))) . ')';
				}
			}
			if ($outside) {
				$outside = $q->expr()->andX(...$outside);
				$q->andWhere($recursive ? $outside : $q->expr()->orX($outside, $q->expr()->eq('state', $q->createNamedParameter('folder'))));
			}
		}
		$q->executeStatement();
	}

	private function below(string $path): string {
		return $this->db->escapeLikeParameter(rtrim($path, '/')) . '/%';
	}

	private function count(string $uid, string $column, string $value): int {
		$q = $this->query($uid);
		return (int)$q->select($q->func()->count('*'))->from(self::TABLE)
			->andWhere($q->expr()->eq($column, $q->createNamedParameter($value)))->executeQuery()->fetchOne();
	}

	/** Documents by indexed path and metadata. Callers must still check the nodes they return. */
	public function matching(string $uid, array $roots, bool $recursive, array $filters = []): IQueryBuilder {
		$q = $this->query($uid);
		$any = [$q->expr()->eq('id', $q->createNamedParameter(0))];
		foreach (array_filter($roots) as $path) {
			$any[] = $q->expr()->eq('folder', $q->createNamedParameter($path));
			if ($recursive) {
				$any[] = $q->expr()->like('folder', $q->createNamedParameter($this->below($path)));
			}
		}
		$q->from(self::TABLE)->andWhere($q->expr()->neq('state', $q->createNamedParameter('folder')))->andWhere($q->expr()->orX(...$any));
		$filters = array_filter($filters, fn ($value) => is_string($value) && $value !== '');
		foreach (['sender', 'kind', 'folder'] as $key) {
			if (isset($filters[$key])) {
				$q->andWhere($q->expr()->eq($key, $q->createNamedParameter($filters[$key])));
			}
		}
		if (isset($filters['date'])) {
			$q->andWhere($q->expr()->like('doc_date', $q->createNamedParameter($this->db->escapeLikeParameter($filters['date']) . '%')));
		}
		if (isset($filters['duplicates'])) {
			$q->andWhere($q->expr()->orX(...array_map(function (string $column) use ($q, $uid): string {
				$groups = $this->db->getQueryBuilder();
				$groups->select($column)->from(self::TABLE)->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)))
					->andWhere($q->expr()->isNotNull($column))->groupBy($column)->having($q->expr()->gt($q->func()->count('*'), $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
				return $q->expr()->in($column, $q->createFunction($groups->getSQL()));
			}, ['digest', 'twin'])));
		}
		$names = isset($filters['tags']) || isset($filters['search']) ? $this->tagNames($uid) : [];
		$tagged = fn (array $ids) => array_map(fn ($id) => $q->expr()->like('tags', $q->createNamedParameter('%,' . $id . ',%')), $ids);
		if (isset($filters['tags'])) {
			$q->andWhere($q->expr()->orX($q->expr()->eq('id', $q->createNamedParameter(0)), ...$tagged(array_keys($names, $filters['tags'], true))));
		}
		if (isset($filters['search'])) {
			$search = mb_strtolower($filters['search']);
			$found = array_keys(array_filter($names, fn ($name) => str_contains(mb_strtolower($name), $search)));
			$q->andWhere($q->expr()->orX(
				$q->expr()->like('terms', $q->createNamedParameter('%' . $this->db->escapeLikeParameter($search) . '%')), ...$tagged($found)));
		}
		return $q;
	}

	/** Paths of indexed folders, including empty ones. Callers must still check them. */
	public function folders(string $uid, int $limit): array {
		$q = $this->query($uid);
		$rows = $q->select('folder', 'name')->from(self::TABLE)->andWhere($q->expr()->eq('state', $q->createNamedParameter('folder')))
			->orderBy('id')->setMaxResults($limit)->executeQuery()->fetchAllAssociative();
		return array_map(fn (array $row) => rtrim($row['folder'], '/') . '/' . $row['name'], $rows);
	}

	/** Names are resolved on every read, so renamed and hidden tags need no reindexing. */
	private function tagNames(string $uid): array {
		$q = $this->query($uid);
		$sets = $q->selectDistinct('tags')->from(self::TABLE)->andWhere($q->expr()->neq('tags', $q->createNamedParameter('')))
			->executeQuery()->fetchFirstColumn();
		return $this->tags->names($uid, array_filter(explode(',', implode(',', $sets))));
	}

	private function options(string $uid, array $roots, bool $recursive): array {
		$options = [];
		foreach (['sender' => 'sender', 'kind' => 'kind', 'date' => 'doc_date', 'folder' => 'folder'] as $key => $column) {
			$q = $this->matching($uid, $roots, $recursive);
			$q->select($column)->andWhere($q->expr()->neq($column, $q->createNamedParameter('')))->groupBy($column);
			if ($key !== 'date') {
				$q->orderBy($q->func()->count('*'), 'DESC')->setMaxResults(self::OPTIONS);
			}
			$options[$key] = $q->executeQuery()->fetchFirstColumn();
		}
		$options['date'] = array_map(fn ($date) => substr($date, 0, 7), $options['date']);
		$options['tags'] = $this->tagNames($uid);
		return array_map(function (array $values): array {
			$values = array_values(array_unique($values));
			sort($values);
			return $values;
		}, $options);
	}

	private function page(Folder $home, string $uid, array $roots, bool $recursive, array $filters, bool $oldest, int $offset, ?int $limit = null): array {
		$total = null;
		if ($limit === null) {
			$limit = self::PAGE;
			$q = $this->matching($uid, $roots, $recursive, $filters);
			$total = (int)$q->select($q->func()->count('*'))->executeQuery()->fetchOne();
		}
		$documents = $stale = $current = [];
		$rejected = 0;
		$q = $this->matching($uid, $roots, $recursive, $filters);
		// Sort identifiers only. Previews in the metadata would make this many times slower.
		$q->select('file_id')->setMaxResults($limit + 1);
		foreach (['doc_date', 'folder', 'name', 'id'] as $column) {
			$q->addOrderBy($column, $oldest ? 'ASC' : 'DESC');
		}
		// Look a little further when nothing on a page is accessible anymore.
		for ($i = 0, $next = $offset; $i < 4 && !$documents && $next !== null; $i++) {
			$ids = array_map('intval', $q->setFirstResult($next)->executeQuery()->fetchFirstColumn());
			$next = count($ids) > $limit ? $next + $limit : null;
			$ids = array_slice($ids, 0, $limit);
			if (!$ids) {
				break;
			}
			$found = [];
			$rows = $this->rows($uid, $ids);
			foreach ($rows as $row) {
				$doc = $this->document($home, $uid, $roots, $recursive, $row);
				$current[(int)$row['file_id']] = $doc && $doc['revision'] === $row['revision'];
				if ($doc) {
					$found[] = $doc;
				} else {
					$rejected++;
				}
				if (!$doc || $doc['revision'] !== $row['revision'] || $doc['path'] !== rtrim($row['folder'], '/') . '/' . $row['name']) {
					$stale[] = (int)$row['file_id'];
				}
			}
			// Unified Search shows no duplicate markers.
			$marks = $total === null ? [] : $this->marks($home, $uid, $roots, $recursive, $rows, $current);
			foreach ($found as $doc) {
				if (isset($marks[$doc['id']]) || empty($filters['duplicates'])) {
					$documents[] = $doc + ['duplicate' => $marks[$doc['id']] ?? null];
				}
			}
		}
		$this->requeue($uid, [...$stale, ...array_keys($current, false, true)]);
		$documents = $this->tagged($uid, $documents);
		// Later pages can hold duplicates whose copies are not accessible anymore, so their number is left out.
		return ['documents' => $documents, 'total' => $total === null || !empty($filters['duplicates']) ? null : $total - $rejected, 'next' => $next];
	}

	/** Queues missed changes, but leaves rows alone that a worker holds right now. */
	private function requeue(string $uid, array $ids): void {
		foreach (array_chunk(array_unique($ids), 1000) as $chunk) {
			$q = $this->query($uid);
			$q->andWhere($q->expr()->in('file_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($q->expr()->gt('due', $q->createNamedParameter(time() + self::CLAIM)))
				->update(self::TABLE)->set('due', $q->createNamedParameter(0))->executeStatement();
		}
	}

	private function tagged(string $uid, array $documents): array {
		$assigned = $this->tags->assigned(array_column($documents, 'id'));
		$names = $this->tags->names($uid, array_merge(...array_values($assigned)));
		foreach ($documents as &$doc) {
			$doc['tags'] = array_values(array_intersect_key($names, array_flip($assigned[$doc['id']] ?? [])));
		}
		return $documents;
	}

	/** Rows with everything needed for a list, in the given order. */
	private function rows(string $uid, array $ids): array {
		$q = $this->query($uid);
		$rows = $q->select('file_id', 'revision', 'state', 'metadata', 'overrides', 'folder', 'name', 'digest', 'twin')->from(self::TABLE)
			->andWhere($q->expr()->in('file_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeQuery()->fetchAllAssociative();
		$order = array_flip($ids);
		usort($rows, fn (array $a, array $b) => $order[$a['file_id']] <=> $order[$b['file_id']]);
		return $rows;
	}

	/** Rows by file ID with the same content, then those with the same sender and reference, as one of the given rows. Access is not checked. */
	private function peers(string $uid, array $rows): array {
		$peers = [];
		// One query per column, because an OR over both keeps databases from using the indexes.
		foreach (['digest', 'twin'] as $column) {
			if ($values = array_values(array_unique(array_filter(array_column($rows, $column))))) {
				$q = $this->query($uid);
				$found = $q->select('file_id', 'revision', 'digest', 'twin')->from(self::TABLE)
					->andWhere($q->expr()->in($column, $q->createNamedParameter($values, IQueryBuilder::PARAM_STR_ARRAY)))
					->orderBy('folder')->addOrderBy('name')->addOrderBy('id')->executeQuery()->fetchAllAssociative();
				$peers += array_column($found, null, 'file_id');
			}
		}
		return $peers;
	}

	/** Marks rows that have another accessible copy right now. Adds the checked peers to $current. */
	private function marks(Folder $home, string $uid, array $roots, bool $recursive, array $rows, array &$current): array {
		$groups = $marks = [];
		$checks = self::CHECKS;
		foreach ($this->peers($uid, $rows) as $peer) {
			$groups['exact' . $peer['digest']][] = $groups['possible' . $peer['twin']][] = $peer;
		}
		foreach ($rows as $row) {
			$id = (int)$row['file_id'];
			foreach ($current[$id] ? ['exact' => $row['digest'], 'possible' => $row['twin']] : [] as $kind => $value) {
				foreach ($value ? $groups[$kind . $value] ?? [] : [] as $peer) {
					$other = (int)$peer['file_id'];
					if ($other === $id) {
						continue;
					}
					if (!isset($current[$other]) && $checks-- <= 0) {
						continue;
					}
					$current[$other] ??= ($this->document($home, $uid, $roots, $recursive, $peer + ['state' => '', 'metadata' => null, 'overrides' => null])['revision'] ?? null) === $peer['revision'];
					if ($current[$other]) {
						$marks[$id] = $kind;
						break 2;
					}
				}
			}
		}
		return $marks;
	}

	/** Accessible copies of a document, identical ones first. */
	private function copies(Folder $home, string $uid, array $roots, bool $recursive, array $row, string $revision, int $offset): array {
		$copies = $stale = [];
		$peers = $revision === $row['revision'] ? $this->peers($uid, [$row]) : [];
		unset($peers[$row['file_id']]);
		for (; $offset < count($peers) && count($stale) < self::CHECKS; $offset += self::PAGE) {
			$ids = array_slice(array_keys($peers), $offset, self::PAGE);
			foreach ($this->rows($uid, $ids) as $i => $peer) {
				$doc = $this->document($home, $uid, $roots, $recursive, $peer);
				if (!$doc || $doc['revision'] !== $peer['revision']) {
					$stale[] = (int)$peer['file_id'];
					continue;
				}
				if (count($copies) === self::PAGE) {
					$this->requeue($uid, $stale);
					return ['copies' => $this->tagged($uid, $copies), 'next' => $offset + $i];
				}
				$copies[] = $doc + ['duplicate' => $peer['digest'] !== null && $peer['digest'] === $row['digest'] ? 'exact' : 'possible'];
			}
		}
		$this->requeue($uid, $stale);
		return ['copies' => $this->tagged($uid, $copies), 'next' => $offset < count($peers) ? $offset : null];
	}

	/** Live access and scope check. Detected values of an outdated revision are left out. */
	public function document(Folder $home, string $uid, array $roots, bool $recursive, array $row): ?array {
		$id = (int)$row['file_id'];
		$node = $home->getFirstNodeById($id);
		if (!$node instanceof File || !$this->allowed($node, $home, $uid) || !self::contains($roots, $path = $this->path($home, $node), $recursive)) {
			return null;
		}
		$etag = $node->getEtag();
		return self::decode($row['overrides']) + ['id' => $id, 'path' => $path, 'revision' => $etag, 'modified' => $node->getMTime(), 'failed' => $row['state'] === 'failed']
			+ ($etag === $row['revision'] ? self::decode($row['metadata']) : []);
	}

	/** Queues a changed node, and with $below everything indexed under that absolute path. */
	public function touch(Node $node, ?string $below = null): void {
		[, $uid, $area] = explode('/', $node->getPath(), 4) + ['', '', ''];
		if ($area !== 'files' || $uid === '' || !($settings = $this->settings($uid))['ids']) {
			return;
		}
		$folder = $node->getType() === FileInfo::TYPE_FOLDER;
		$indexable = $folder ? $settings['recursive'] : (bool)preg_match(self::FILES, $node->getName());
		if (!$folder && !$indexable && $below === null) {
			return;
		}
		$prefix = '/' . $uid . '/files';
		if ($folder && $below !== null && str_starts_with($below, $prefix . '/')) {
			$path = substr($below, strlen($prefix));
			$q = $this->query($uid);
			$q->update(self::TABLE)->set('due', $q->createNamedParameter(0))->andWhere($q->expr()->orX(
				$q->expr()->eq('folder', $q->createNamedParameter($path)),
				$q->expr()->like('folder', $q->createNamedParameter($this->below($path)))))->executeStatement();
		}
		$path = substr($node->getPath(), strlen($prefix)) ?: '/';
		// Without $below the content was written. The revision alone can miss a second write within the same second.
		if ($this->write($uid, $node->getId(), ['due' => 0] + ($below === null ? ['digest' => null] : [])) || !$indexable || str_contains($path, '/.')) {
			return;
		}
		if ($this->row($uid, $node->getParent()->getId())) {
			$this->insert($uid, $node->getId(), $path, $folder);
		}
	}

	/** Reads all documents again, for all accounts. They wait with the periodic checks, so changed files go first. */
	public function again(): void {
		$q = $this->db->getQueryBuilder();
		$q->update(self::TABLE)->set('again', $q->createNamedParameter(1))
			->where($q->expr()->in('state', $q->createNamedParameter(self::READ, IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
		$q = $this->db->getQueryBuilder();
		$q->update(self::TABLE)->set('due', $q->createNamedParameter(time()))
			->where($q->expr()->in('state', $q->createNamedParameter(self::READ, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($q->expr()->neq('due', $q->createNamedParameter(0)))->executeStatement();
	}

	/** Tag events do not name an owner. */
	public function retag(array $fileIds): void {
		foreach (array_chunk(array_map('intval', $fileIds), 1000) as $chunk) {
			$q = $this->db->getQueryBuilder();
			$q->update(self::TABLE)->set('due', $q->createNamedParameter(0))
				->where($q->expr()->in('file_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
		}
	}

	/** Works through queued rows and, when asked, those due for a periodic check. */
	public function work(string $uid, int $seconds, bool $reconcile = false): void {
		$deadline = time() + $seconds;
		while (true) {
			// Other requests change the settings while this runs.
			$settings = $this->settings($uid, true);
			if (!$settings['ids']) {
				$this->clear($uid);
				return;
			}
			$q = $this->query($uid);
			$q->select('file_id', 'due')->from(self::TABLE)
				->andWhere($q->expr()->lte('due', $q->createNamedParameter($reconcile ? time() : 0)));
			if ($settings['paused']) {
				// Existing results stay available, so their paths and tags are still kept current.
				$q->andWhere($q->expr()->in('state', $q->createNamedParameter(self::READ, IQueryBuilder::PARAM_STR_ARRAY)));
			}
			$rows = $q
				->orderBy('due')->addOrderBy('id')->setMaxResults(20)->executeQuery()->fetchAllAssociative();
			if (!$rows) {
				return;
			}
			$home ??= $this->root->getUserFolder($uid);
			$roots = $this->roots($home, $uid, $settings['ids']);
			foreach ($rows as $row) {
				if (time() >= $deadline) {
					return;
				}
				$claim = time() + self::CLAIM;
				$id = (int)$row['file_id'];
				try {
					if ($this->write($uid, $id, ['due' => $claim], (int)$row['due'])) {
						$this->index($home, $uid, $id, $roots, $settings['recursive'], $settings['paused'], $claim, $deadline);
					}
				} catch (\Throwable $error) {
					$this->logger->warning('Filing could not index a document', ['file' => $id, 'exception' => $error]);
				}
			}
		}
	}

	public function forget(string $uid): void {
		$this->query($uid)->delete(self::TABLE)->executeStatement();
	}

	/** Removes rows a worker added while the last folder was removed. */
	private function clear(string $uid): void {
		$key = 'filing/' . md5('index/' . $uid);
		try {
			$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return;
		}
		try {
			// A folder may have been added again in the meantime.
			if (!$this->settings($uid, true)['ids']) {
				$this->forget($uid);
			}
		} finally {
			$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function index(Folder $home, string $uid, int $id, array $roots, bool $recursive, bool $paused, int $claim, int $deadline): void {
		$node = $home->getFirstNodeById($id);
		$path = $node ? $this->path($home, $node) : '';
		// Spread the periodic checks, so a large library is verified in small batches.
		$next = ['due' => time() + self::DAY + random_int(0, self::DAY)];
		if ((!$node instanceof File && !$node instanceof Folder) || !$this->allowed($node, $home, $uid) || !self::contains($roots, $path, $recursive)
			|| (!$recursive && $node instanceof Folder && !isset($roots[$id]))) {
			if (array_key_exists($id, $roots)) {
				// An unavailable root can come back.
				$this->write($uid, $id, $next, $claim);
				return;
			}
			$q = $this->query($uid, $id);
			$q->delete(self::TABLE)->andWhere($q->expr()->eq('due', $q->createNamedParameter($claim)))->executeStatement();
			return;
		}
		$etag = $node->getEtag();
		if ($node instanceof Folder) {
			$done = $this->discover($node, $uid, $path, $recursive, $deadline);
			$this->write($uid, $id, self::columns($path, [], '') + ['state' => 'folder', 'revision' => $etag] + ($done ? $next : ['due' => 0]), $claim);
			return;
		}
		$values = [];
		$row = $this->row($uid, $id);
		$changed = $row['revision'] !== $etag || !in_array($row['state'], self::READ, true);
		if ($changed) {
			if ($paused) {
				// Read after resuming. Pending rows are skipped until then.
				$this->write($uid, $id, ['state' => 'pending', 'due' => 0], $claim);
				return;
			}
			$row['digest'] = null;
		}
		if ($row['digest'] === null && !$paused) {
			$values['digest'] = $this->digest($node, $deadline);
			if ($values['digest'] === null && time() >= $deadline) {
				// Cron tries again with more time.
				$next = ['due' => time()];
			}
		}
		if ($changed || (!$paused && (int)$row['again'] === 1)) {
			$read = $this->extract($node);
			// Reading can fail on a busy server. That must not remove text that was read before.
			$worse = $read['state'] === 'failed'
				|| ($read['state'] === 'partial' && ($row['state'] === 'ready' || strlen($read['body']) < strlen((string)$row['body'])));
			$values += ($changed || !$worse ? $read : []) + ['revision' => $etag, 'again' => 0];
			// The text can take a while. Use the overrides as they are now.
			$row = $values + ($this->row($uid, $id) ?: $row);
		}
		$ids = $this->tags->assigned([$id])[$id] ?? [];
		$fields = self::decode($row['overrides']) + self::decode($row['metadata']);
		$this->write($uid, $id, $values + self::columns($path, $fields, (string)$row['body'])
			+ ['tags' => $ids ? ',' . implode(',', $ids) . ',' : ''] + $next, $claim);
	}

	/** Queues unknown children. Access is checked when their turn comes. */
	private function discover(Folder $folder, string $uid, string $path, bool $recursive, int $deadline): bool {
		$children = [];
		foreach ($folder->getDirectoryListing() as $child) {
			if (!str_starts_with($child->getName(), '.')
				&& ($child instanceof Folder ? $recursive : preg_match(self::FILES, $child->getName()))) {
				$children[$child->getId()] = $child;
			}
		}
		foreach (array_chunk($children, 500, true) as $chunk) {
			$q = $this->query($uid);
			$known = $q->select('file_id')->from(self::TABLE)
				->andWhere($q->expr()->in('file_id', $q->createNamedParameter(array_keys($chunk), IQueryBuilder::PARAM_INT_ARRAY)))
				->executeQuery()->fetchFirstColumn();
			$this->db->beginTransaction();
			try {
				foreach (array_diff_key($chunk, array_flip($known)) as $id => $child) {
					$this->insert($uid, $id, rtrim($path, '/') . '/' . $child->getName(), $child instanceof Folder);
				}
				$this->db->commit();
			} catch (\Throwable $error) {
				$this->db->rollBack();
				throw $error;
			}
			if (time() >= $deadline) {
				return false;
			}
		}
		return true;
	}

	/** Null when the content is empty, too large, not readable or not read in time. */
	private function digest(File $file, int $deadline): ?string {
		$left = $file->getSize();
		if ($left < 1 || $left > self::HASH_LIMIT) {
			return null;
		}
		try {
			$input = $file->fopen('r');
			if (!$input) {
				return null;
			}
			try {
				$hash = hash_init('sha256');
				while ($left > 0 && time() < $deadline && ($read = hash_update_stream($hash, $input, 8388608))) {
					$left -= $read;
				}
			} finally {
				fclose($input);
			}
			return $left === 0 ? hash_final($hash) : null;
		} catch (\Throwable) {
			return null;
		}
	}

	private function extract(File $file): array {
		$result = $this->extractor->read($file, true);
		$text = $result['text'] ?? '';
		$meta = Naming::fields($text) + ['ocr' => $result['ocr'] ?? false, 'thumbnail' => $result['thumbnail'] ?? null];
		$meta['sender'] = Naming::sender($text);
		$meta['kind'] = match (true) {
			(bool)preg_match('/\b(invoice|rechnung|rechnungsnummer|rechnungsnr)\b/iu', $text) => 'Invoice',
			(bool)preg_match('/\b(receipt|quittung|kassenbon)\b/iu', $text) => 'Receipt',
			(bool)preg_match('/\b(contract|vertrag)\b/iu', $text) => 'Contract',
			default => 'Other',
		};
		return ['state' => !$text ? 'failed' : ($result['complete'] ? 'ready' : 'partial'), 'body' => $text, 'metadata' => json_encode($meta, JSON_THROW_ON_ERROR)];
	}

	public static function validChanges(array $changes): bool {
		if (!empty($changes['date']) && (!is_string($changes['date'])
			|| !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $changes['date'], $parts)
			|| !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]))) {
			return false;
		}
		foreach ($changes as $key => $value) {
			if (!in_array($key, ['sender', 'date', 'kind', 'number', 'amount'], true) || !is_string($value) || strlen($value) > 160) {
				return false;
			}
		}
		return true;
	}
}
