<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * Proposes rules from where similar documents already are. Read-only: rules are only saved by the editor.
 * Group sizes from the index select what to look at. Everything returned comes from documents that passed the live check.
 */
final class Suggestions {
	// A monthly bill gets there within half a year. In smaller groups a single document decides the outcome.
	private const MINIMUM = 5;
	// One exception in five. Used for the share of a group in one folder and for the matches of a rule.
	private const CONSISTENT = 0.8;
	// Share of a group that must contain a word, so a few bad scans do not hide it.
	private const STABLE = 0.9;
	private const WORDS = 4;
	// Bounds: senders compared by folder, groups opened per request, documents read per group or check, results.
	private const SENDERS = 200;
	private const TRIED = 15;
	private const SAMPLE = 50;
	private const SHOWN = 5;
	private const RULES = 10;
	// Words that tell the detected document types apart, see Library::extract.
	private const KINDS = ['invoice', 'rechnung', 'receipt', 'quittung', 'contract', 'vertrag'];
	private const LEGAL = ['gmbh', 'inc', 'ltd', 'llc', 'mbh', 'the', 'der', 'die', 'das', 'und', 'and'];

	private string $uid = '';
	private Folder $home;
	private array $roots = [];
	private bool $recursive = true;
	/** @var array<int, string> Paths of all watched folders. Their documents are not filed yet. */
	private array $watched = [];
	private array $rules = [];
	/** @var array<int, ?array> Live check results of this request. */
	private array $live = [];

	public function __construct(private Library $library, private Filer $filer, private IConfig $config, private IDBConnection $db) {
	}

	/** Returns null if the folder is not watched. */
	public function find(string $uid, int $id, array $skip = []): ?array {
		if (!$this->load($uid, $id)) {
			return null;
		}
		$found = [];
		$state = array_filter($this->roots) ? 'few' : 'library';
		if ($state === 'few') {
			[$enough, $groups] = $this->groups();
			$state = $enough ? 'none' : 'few';
			$groups = array_filter($groups, fn (array $group) => !in_array(self::key(...$group), $skip, true));
			foreach (array_slice($groups, 0, self::TRIED) as $group) {
				if (count($found) >= min(self::SHOWN, self::RULES - count($this->rules))) {
					break;
				}
				if ($suggestion = $this->propose(...$group)) {
					$found[] = $suggestion;
				}
			}
		}
		return ['state' => $found ? 'found' : $state, 'suggestions' => $found];
	}

	/** Checks other words for a group. The destination is derived again and cannot be passed in. */
	public function check(string $uid, int $id, string $sender, string $kind, array $words, array $excludes, string $pattern): ?array {
		$conditions = [];
		foreach (array_filter(['contains' => $words, 'excludes' => $excludes]) as $op => $terms) {
			$conditions[] = ['field' => 'text', 'op' => $op, 'value' => implode(' ', array_filter($terms, 'is_string'))];
		}
		$valid = Rule::validate($conditions, 'all', Rule::PRIORITY);
		return $valid && ($pattern === '' || Naming::valid($pattern)) && $this->load($uid, $id)
			? $this->propose($sender, $kind, $valid['conditions'], $pattern) : null;
	}

	private function load(string $uid, int $id): bool {
		$this->uid = $uid;
		$this->live = $this->watched = [];
		[$this->home, $this->roots, $this->recursive] = $this->library->scope($uid);
		foreach ($this->config->getUserKeys($uid, 'filing') as $key) {
			if (str_starts_with($key, 'watch_')) {
				$folder = $this->home->getFirstNodeById((int)substr($key, 6));
				if ($folder instanceof Folder) {
					$this->watched[$folder->getId()] = '/' . trim($this->home->getRelativePath($folder->getPath()), '/');
				}
			}
		}
		$this->rules = Rule::rules($this->config->getUserValue($uid, 'filing', 'rule_' . $id));
		return isset($this->watched[$id]);
	}

	private static function key(string $sender, string $kind): string {
		return $sender . "\n" . $kind;
	}

	/** Splits date folders the way Naming::folders creates them. */
	public static function base(string $folder): array {
		return preg_match('~^(.*)/((?:19|20)\d\d(/(?:0[1-9]|1[0-2]))?)$~D', $folder, $parts)
			? [$parts[1] ?: '/', isset($parts[3]) ? 'month' : 'year', $parts[2]] : [$folder, '', ''];
	}

	/** The folder that holds nearly all documents, from a map of folders to counts. */
	public static function clear(array $folders): ?string {
		$most = max($folders ?: [0]);
		return $most >= self::MINIMUM && $most >= self::CONSISTENT * array_sum($folders) ? (string)array_search($most, $folders, true) : null;
	}

	/** Readable documents of the library outside the watched folders. */
	private function documents(array $filters = []): IQueryBuilder {
		$q = $this->library->matching($this->uid, $this->roots, $this->recursive, $filters);
		$q->andWhere($q->expr()->eq('state', $q->createNamedParameter('ready')));
		foreach ($this->watched as $path) {
			$q->andWhere($q->expr()->neq('folder', $q->createNamedParameter($path)));
		}
		return $q;
	}

	/** Counts in the index. Returns whether any sender has enough documents, and the groups with a clear folder. */
	private function groups(): array {
		$q = $this->documents();
		// ponytail: only the 200 most frequent senders are compared, page through them if large archives need more.
		$senders = $q->select('sender')->andWhere($q->expr()->neq('sender', $q->createNamedParameter('')))
			->groupBy('sender')->orderBy($q->func()->count('*'), 'DESC')->setMaxResults(self::SENDERS)->executeQuery()->fetchFirstColumn();
		$q = $this->documents();
		$rows = $q->select('sender', 'kind', 'folder')->selectAlias($q->func()->count('*'), 'amount')
			->andWhere($q->expr()->in('sender', $q->createNamedParameter($senders, IQueryBuilder::PARAM_STR_ARRAY)))
			->groupBy('sender', 'kind', 'folder')->executeQuery()->fetchAllAssociative();
		$counts = [];
		foreach ($rows as ['sender' => $sender, 'kind' => $kind, 'folder' => $folder, 'amount' => $amount]) {
			foreach (array_unique(['', (string)$kind]) as $type) {
				$base = self::base($folder)[0];
				$counts[$sender][$type][$base] = ($counts[$sender][$type][$base] ?? 0) + (int)$amount;
			}
		}
		$enough = false;
		$groups = $sizes = [];
		foreach ($counts as $sender => $kinds) {
			$enough = $enough || array_sum($kinds['']) >= self::MINIMUM;
			// Document types only matter if the sender alone does not decide.
			foreach (self::clear($kinds['']) !== null ? ['' => $kinds['']] : $kinds as $kind => $folders) {
				if (self::clear($folders) !== null) {
					$groups[] = [(string)$sender, (string)$kind];
					$sizes[] = max($folders);
				}
			}
		}
		arsort($sizes);
		return [$enough, array_map(fn (int $index) => $groups[$index], array_keys($sizes))];
	}

	/** Reads the most recent documents of a query and keeps those that pass the live check with current text. */
	private function read(IQueryBuilder $q): array {
		// Sort identifiers only, the text would make this slow.
		$ids = array_map('intval', $q->select('file_id')->orderBy('doc_date', 'DESC')->addOrderBy('id', 'DESC')
			->setMaxResults(self::SAMPLE)->executeQuery()->fetchFirstColumn());
		$q = $this->documents();
		$rows = $q->select('file_id', 'revision', 'state', 'body', 'digest')
			->andWhere($q->expr()->in('file_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeQuery()->fetchAllAssociative();
		$documents = array_fill_keys($ids, null);
		$seen = [];
		foreach ($rows as $row) {
			$id = (int)$row['file_id'];
			if (!array_key_exists($id, $this->live)) {
				$this->live[$id] = $this->library->document($this->home, $this->uid, $this->roots, $this->recursive, $row + ['overrides' => null, 'metadata' => null]);
			}
			$doc = $this->live[$id];
			$folder = $doc ? dirname($doc['path']) : '';
			if ($doc && $doc['revision'] === $row['revision'] && !in_array($folder, $this->watched, true)) {
				// Copies of one document in the same place are no further evidence.
				if ($row['digest'] !== null && isset($seen[$row['digest'] . self::base($folder)[0]])) {
					continue;
				}
				$seen[$row['digest'] . self::base($folder)[0]] = true;
				$documents[$id] = ['id' => $id, 'name' => basename($doc['path']), 'text' => (string)$row['body']]
					+ array_combine(['base', 'grouping', 'dates'], self::base($folder));
			}
		}
		return [array_values(array_filter($documents)), count($ids) === self::SAMPLE];
	}

	/** A folder followed by its indexed date folders. Exact names, because NOT LIKE ignores escaped characters on SQLite. */
	private function folders(string $base): array {
		$q = $this->documents();
		$known = $q->selectDistinct('folder')
			->andWhere($q->expr()->like('folder', $q->createNamedParameter($this->db->escapeLikeParameter(rtrim($base, '/')) . '/%')))
			->executeQuery()->fetchFirstColumn();
		return [$base, ...array_filter($known, fn (string $folder) => self::base($folder)[0] === $base && $folder !== $base)];
	}

	/** Documents a rule matches, either in the given folders or everywhere else. */
	private function matches(array $conditions, array $folders, bool $inside): array {
		$q = $this->documents();
		foreach ($conditions as ['op' => $op, 'value' => $value]) {
			foreach ($op === 'contains' ? explode(' ', $value) : [] as $word) {
				// The terms column holds the lower case text, so this only skips documents the rule cannot match.
				$q->andWhere($q->expr()->like('terms', $q->createNamedParameter('%' . $word . '%')));
			}
		}
		$names = $q->createNamedParameter($folders, IQueryBuilder::PARAM_STR_ARRAY);
		$q->andWhere($inside ? $q->expr()->in('folder', $names) : $q->expr()->notIn('folder', $names));
		[$documents, $more] = $this->read($q);
		$documents = array_filter($documents, fn (array $doc) => ($doc['base'] === $folders[0]) === $inside);
		return [self::matching($documents, $conditions), $more];
	}

	private static function matching(array $documents, array $conditions): array {
		return array_values(array_filter($documents, fn (array $doc) => !$conditions || self::applies(['conditions' => $conditions], $doc)));
	}

	private static function applies(array $rule, array $document): bool {
		return Rule::select([$rule], $document['name'], $document['text']) !== null;
	}

	private function propose(string $sender, string $kind, ?array $conditions = null, string $pattern = ''): ?array {
		[$group, $more] = $this->read($this->documents(['sender' => $sender, 'kind' => $kind]));
		$base = $sender === '' ? null : self::clear(array_count_values(array_column($group, 'base')));
		if ($base === null) {
			return null;
		}
		$filed = array_values(array_filter($group, fn (array $doc) => $doc['base'] === $base));
		$enough = fn (array $documents) => count($documents) >= self::CONSISTENT * count($filed);
		$grouping = '';
		foreach (['year', 'month'] as $level) {
			if ($enough(array_filter($filed, fn (array $doc) => $doc['grouping'] === $level))) {
				$grouping = $level;
			}
		}
		// Documents lying in the home folder itself are not filed.
		if (($base === '/' && $grouping === '') || !$this->usable($base)
			|| $enough(array_filter($filed, fn (array $doc) => (bool)array_filter($this->rules, fn (array $rule) => self::applies($rule, $doc))))) {
			return null;
		}
		$folders = $this->folders($base);
		$conditions ??= $this->conditions($filed, $sender, $folders);
		if (!$conditions || !$enough(self::matching($filed, $conditions))
			|| in_array($conditions, array_map(Rule::conditions(...), $this->rules), true)) {
			return null;
		}
		[$matched, $moreMatched] = $this->matches($conditions, $folders, true);
		[$wrong, $moreWrong] = $this->matches($conditions, $folders, false);
		if (count($matched) < self::MINIMUM || count($matched) < self::CONSISTENT * (count($matched) + count($wrong))) {
			return null;
		}
		if ($pattern !== '' && !$enough(array_filter($filed, fn (array $doc) => Naming::render($pattern, $doc['text'], $doc['name']) !== null))) {
			$pattern = '';
		}
		return [
			'key' => self::key($sender, $kind), 'sender' => $sender, 'kind' => $kind,
			'destination' => $base, 'grouping' => $grouping, 'conditions' => $conditions, 'pattern' => $pattern,
			'filed' => count($filed), 'total' => count($group), 'recent' => $more,
			// Files a date folder rule would put where they are now. Others would stay in Review or go elsewhere.
			'dated' => $grouping === '' ? count($filed) : count(array_filter($filed,
				fn (array $doc) => implode('/', Naming::folders($grouping, $doc['text']) ?? []) === $doc['dates'])),
			'matched' => count($matched), 'wrong' => count($wrong), 'limited' => $moreMatched || $moreWrong,
			'names' => array_slice(array_column($wrong, 'name'), 0, 3),
			'examples' => array_slice(array_column($filed, 'id'), 0, 3), 'others' => array_slice(array_column($wrong, 'id'), 0, 2),
		];
	}

	/** The same requirements as for saving and running a rule. */
	private function usable(string $path): bool {
		if ($path !== '/' && !$this->home->nodeExists($path)) {
			return false;
		}
		$folder = $path === '/' ? $this->home : $this->home->get($path);
		return $folder instanceof Folder && $folder->isCreatable() && !isset($this->watched[$folder->getId()])
			&& $this->filer->privateNode($folder, $this->home, $this->uid);
	}

	/** Up to two words of the sender, then more words as long as they rule out at least half of the wrong matches. */
	private function conditions(array $filed, string $sender, array $folders): array {
		$frequency = [];
		foreach ($filed as $doc) {
			foreach (self::vocabulary($doc) as $word => $_) {
				$frequency[$word] = ($frequency[$word] ?? 0) + 1;
			}
		}
		$stable = array_map('strval', array_keys(array_filter($frequency, fn (int $count) => $count >= self::STABLE * count($filed))));
		$stable = array_values(array_filter($stable, fn (string $word) => Rule::validWords([$word]) && !in_array($word, self::LEGAL, true)));
		$words = array_slice(array_values(array_intersect(array_unique(Rule::tokens($sender)), $stable)), 0, 2);
		$rest = array_unique([...array_intersect(self::KINDS, $stable), ...array_filter($stable, fn (string $word) => mb_strlen($word) > 4)]);
		while (true) {
			sort($words);
			$conditions = $words ? [['field' => 'text', 'op' => 'contains', 'value' => implode(' ', $words)]] : [];
			$wrong = count($words) < self::WORDS ? array_map(self::vocabulary(...), $this->matches($conditions, $folders, false)[0]) : [];
			$best = '';
			$left = intdiv(count($wrong), 2) + 1;
			foreach ($wrong ? array_diff($rest, $words) : [] as $word) {
				$hits = count(array_filter($wrong, fn (array $vocabulary) => isset($vocabulary[$word])));
				if ($hits < $left) {
					[$best, $left] = [$word, $hits];
				}
			}
			if ($best === '') {
				return $conditions;
			}
			$words[] = $best;
		}
	}

	/** Distinct words from the beginning of a document as keys, in order. */
	private static function vocabulary(array $document): array {
		return array_fill_keys(Rule::tokens(mb_substr($document['text'], 0, 8000)), true);
	}
}
