<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * Proposes rules and destinations from where similar documents already are. Read-only: rules are only saved by the editor.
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
	// Names of folders for a document type, compared as whole words or endings like Stromrechnungen, but not Gehaltsabrechnungen.
	private const TYPES = [
		'invoice' => ['invoice', 'invoices', 'bill', 'bills', 'rechnung', 'rechnungen'],
		'receipt' => ['receipt', 'receipts', 'quittung', 'quittungen', 'kassenbon', 'kassenbons', 'beleg', 'belege'],
		'contract' => ['contract', 'contracts', 'vertrag', 'verträge', 'vertraege'],
		'insurance' => ['insurance', 'insurances', 'versicherung', 'versicherungen'],
		'letter' => ['letter', 'letters', 'brief', 'briefe', 'korrespondenz', 'correspondence'],
	];
	private const COMMON = ['scan', 'scans', 'document', 'documents', 'dokument', 'dokumente', 'file', 'files', 'pdf', 'png', 'jpg', 'jpeg', 'for', 'from', 'von', 'vom', 'für', 'other', 'deutschland', 'germany'];
	private const FOLDERS = 5000;
	// Folders in one prompt: the best matches and those directly in the archive.
	private const MATCHES = 30;
	private const TOP = 20;
	private const OPTIONS = 3;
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
	/** Shared by all documents of a request. */
	private ?array $senders = null;
	private array $names = [];
	private array $siblings = [];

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
		$this->live = $this->watched = $this->names = $this->siblings = [];
		$this->senders = null;
		[$this->home, $this->roots, $this->recursive] = $this->library->scope($uid);
		foreach ($this->config->getUserKeys($uid, 'filing') as $key) {
			if (str_starts_with($key, 'watch_')) {
				$folder = $this->home->getFirstNodeById((int)substr($key, 6));
				if ($folder instanceof Folder) {
					$this->watched[$folder->getId()] = $this->relative($folder);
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

	/** Readable documents of the library outside the watched folders. Rules need the whole text, a folder suggestion does not. */
	private function documents(array $filters = [], bool $partial = false): IQueryBuilder {
		$q = $this->library->matching($this->uid, $this->roots, $this->recursive, $filters);
		$q->andWhere($q->expr()->in('state', $q->createNamedParameter($partial ? ['ready', 'partial'] : ['ready'], IQueryBuilder::PARAM_STR_ARRAY)));
		foreach ($this->watched as $path) {
			$q->andWhere($q->expr()->neq('folder', $q->createNamedParameter($path)));
		}
		return $q;
	}

	/**
	 * Where a document probably belongs: next to others of the same sender, otherwise a folder named after its sender or type.
	 * Only a suggestion for the Inbox, so fewer documents are enough than for a rule.
	 * The best options come along. AI folders are untrusted and checked here, right before they are shown.
	 * @param array<int, array{name: string, category: string, sender: string, folders: array}> $files by file ID
	 */
	public function destinations(string $uid, array $files): array {
		$this->load($uid, 0);
		$found = [];
		foreach ($files as $id => ['name' => $name, 'category' => $category, 'sender' => $sender, 'folders' => $folders]) {
			$found[] = ['id' => (string)$id] + $this->destination($uid, $id, $name, $category, $sender, $folders);
		}
		return $found;
	}

	private function destination(string $uid, int $file, string $name, string $category, string $sender, array $folders): array {
		$node = $this->home->getFirstNodeById($file);
		if (!$node instanceof File) {
			return ['path' => null, 'reason' => 'none', 'options' => []];
		}
		$current = $this->relative($node->getParent());
		$library = (bool)array_filter($this->roots);
		[$best, $others, $reason] = $this->local($uid, $node, $current, $library, $name, $category, $sender);
		[$known, $new] = $this->proposed($folders, $this->candidates($library, $node->getParent()));
		if ($reason !== 'here') {
			$best ??= $known[0] ?? null;
		}
		$options = [];
		foreach ([...($best ? [$best] : []), ...$known, ...$others] as $option) {
			$options[$option['path']] ??= $option;
		}
		unset($options[$current]);
		$options = [...array_slice(array_values($options), 0, self::OPTIONS - count($new)), ...$new];
		return ($best ?? ['path' => null, 'reason' => $reason]) + ['options' => $options];
	}

	/** The clear match, other folders that fit, and the reason if there is no clear match. */
	private function local(string $uid, File $node, string $current, bool $library, string $name, string $category, string $sender): array {
		$file = $node->getId();
		$words = self::words(pathinfo($name, PATHINFO_FILENAME));
		if ($library) {
			$q = $this->library->matching($uid, $this->roots, $this->recursive);
			$row = $q->select('sender', 'kind', 'revision')->andWhere($q->expr()->eq('file_id', $q->createNamedParameter($file)))->executeQuery()->fetchAllAssociative()[0] ?? null;
			if ($row && $row['revision'] === $node->getEtag()) {
				$sender = $row['sender'] ?: $sender;
				$category = $category ?: strtolower($row['kind']);
			}
		}
		$category = isset(self::TYPES[$category]) ? $category : '';
		foreach ($category === '' ? self::TYPES : [] as $type => $names) {
			if (array_intersect($names, $words)) {
				$category = $type;
				break;
			}
		}
		if ($library && ($senders = $this->senders($sender, $words)) && ($found = $this->siblings($senders, $category))) {
			// Already with the others counts as an answer, too.
			return $found['path'] === $current ? [null, [], 'here'] : [$found, [], ''];
		}
		$words = array_diff(array_unique([...$words, ...self::words($sender)]), ...array_values(self::TYPES));
		if (!$words && $category === '') {
			return [null, [], $library ? 'none' : 'library'];
		}
		$scores = $matches = [];
		foreach ($this->candidates($library, $node->getParent()) as $path => [$own, $parents]) {
			$path = (string)$path;
			$hits = array_values(array_filter($words, fn (string $word) => (bool)array_filter($own, fn (string $other) => self::alike($word, $other))));
			$typed = $category !== '' && array_filter($own, fn (string $word) => in_array($word, self::TYPES[$category], true)
				|| array_filter(self::TYPES[$category], fn (string $type) => mb_strlen($type) > 6 && str_ends_with($word, $type) && !str_ends_with($word, 'ab' . $type)));
			if ($hits || $typed) {
				// A parent like Telekom decides between several folders named Invoices.
				$above = count(array_filter($words, fn (string $word) => in_array($word, $parents, true)));
				$scores[$path] = 6 * count($hits) + ($typed ? 4 : 0) + min(3, $above);
				$matches[$path] = [...$hits, ...($typed ? [$category] : [])];
			}
		}
		arsort($scores);
		$found = [];
		foreach (array_slice(array_keys($scores), 0, 2 * self::OPTIONS) as $path) {
			if ($path !== $current && $this->usable($path)) {
				$found[] = ['path' => $path, 'reason' => 'name', 'words' => $matches[$path]];
			}
		}
		$top = array_slice(array_values($scores), 0, 2);
		if ($found && $found[0]['path'] === array_key_first($scores) && $top[0] !== ($top[1] ?? 0)) {
			return [$found[0], array_slice($found, 1), ''];
		}
		return [null, $found, $found ? 'tie' : ($library || $scores ? 'none' : 'library')];
	}

	/**
	 * Folders from an AI answer that work for the user: known ones, and at most one that does not exist yet below a known one.
	 * @return array{list<array>, list<array>}
	 */
	private function proposed(array $folders, array $candidates): array {
		$known = $new = [];
		$paths = $folders ? array_keys($candidates) : [];
		$paths = array_combine(array_map('mb_strtolower', $paths), $paths);
		foreach (array_slice($folders, 0, Classifier::FOLDERS) as $folder) {
			$folder = self::base('/' . trim($folder, '/ '))[0];
			$parent = $paths[mb_strtolower(dirname($folder))] ?? null;
			$path = $paths[mb_strtolower($folder)] ?? ($parent === null ? null : $parent . '/' . basename($folder));
			if ($path === null || !self::named(basename($path))) {
				continue;
			}
			if ($this->home->nodeExists($path)) {
				if ($this->usable($path)) {
					$known[] = ['path' => $path, 'reason' => 'ai'];
				}
			} elseif (!$new && $parent !== null && $this->usable($parent)) {
				$new[] = ['path' => $path, 'reason' => 'ai', 'new' => true];
			}
		}
		return [$known, $new];
	}

	/** Whether a folder can get this name on every system, without hidden or misleading characters. */
	private static function named(string $name): bool {
		return strlen($name) <= 100 && preg_match('~^(?![. ])[^\\\\/:*?"<>|\x00-\x1f\x7f\p{Cf}]+(?<![. ])$~u', $name) === 1;
	}

	/**
	 * Folders AI can choose from: the one with other documents of the sender, those with a name that occurs in the text, and the top level of the archive.
	 * Only folders the user could file to, so names of shared and watched ones are not sent.
	 */
	public function known(string $uid, int $file, string $text): array {
		$this->load($uid, 0);
		$node = $this->home->getFirstNodeById($file);
		if (!$node instanceof File) {
			return [];
		}
		$words = [];
		foreach (self::words($text) as $word) {
			$words += array_fill_keys(self::stems($word), true);
		}
		$hits = fn (array $names): int => count(array_filter($names, fn (string $name) => (bool)array_filter(self::stems($name), fn (string $stem) => isset($words[$stem]))));
		$library = (bool)array_filter($this->roots);
		$scores = $top = [];
		foreach ($this->candidates($library, $node->getParent()) as $path => [$own, $parents]) {
			if ($score = 3 * $hits($own) + min(2, $hits($parents))) {
				$scores[$path] = $score;
			}
			if (in_array($path, $this->roots, true) || in_array(dirname($path), $this->roots, true)) {
				$top[] = $path;
			}
		}
		arsort($scores);
		sort($top);
		$sender = $library ? Naming::sender($text) : '';
		$siblings = $sender === '' ? null : $this->siblings($this->senders($sender, []), '');
		$paths = [...($siblings ? [$siblings['path']] : []), ...array_slice(array_keys($scores), 0, self::MATCHES), ...array_slice($top, 0, self::TOP)];
		return array_values(array_filter(array_unique($paths), $this->usable(...)));
	}

	/** The word without a plural ending. */
	private static function stems(string $word): array {
		$stems = [$word];
		foreach (['s', 'es', 'e', 'n', 'en'] as $end) {
			if (str_ends_with($word, $end) && mb_strlen($word) - strlen($end) > 3) {
				$stems[] = substr($word, 0, -strlen($end));
			}
		}
		return $stems;
	}

	private function relative(Node $node): string {
		return '/' . trim($this->home->getRelativePath($node->getPath()), '/');
	}

	/** Words that can tell folders apart. */
	private static function words(string $text): array {
		preg_match_all('/\pL{3,}/u', mb_strtolower($text), $found);
		return array_values(array_unique(array_diff($found[0], self::COMMON, self::LEGAL)));
	}

	/** Equal except for a plural ending. */
	private static function alike(string $one, string $other): bool {
		[$short, $long] = mb_strlen($one) < mb_strlen($other) ? [$one, $other] : [$other, $one];
		return $short === $long || (mb_strlen($short) > 3 && str_starts_with($long, $short) && in_array(mb_substr($long, mb_strlen($short)), ['s', 'es', 'e', 'n', 'en'], true));
	}

	/**
	 * Indexed senders that are the given one, otherwise the closest that only differ in extra words, like Telekom and Deutsche Telekom AG.
	 * Without a sender those whose words are all in the name, the longest first. A single shared word such as a city is not enough.
	 */
	private function senders(string $sender, array $words): array {
		if ($sender !== '') {
			$q = $this->documents(['sender' => $sender], true);
			if ($q->select('file_id')->setMaxResults(1)->executeQuery()->fetchFirstColumn()) {
				return [$sender];
			}
		}
		$types = array_merge(...array_values(self::TYPES));
		$given = array_diff(self::words($sender), $types);
		$words = $given ?: array_diff($words, $types);
		$ranks = [];
		foreach ($words ? $this->frequent() : [] as $known) {
			$parts = array_diff(self::words($known), $types);
			$extra = count(array_diff($parts, $words));
			$missing = count(array_diff($words, $parts));
			if ($parts && ($extra === 0 || ($given && $missing === 0))) {
				$ranks[$known] = $extra + $missing;
			}
		}
		return array_map('strval', array_keys($ranks, min($ranks ?: [0]), true));
	}

	/** The folder with more than half of the documents of these senders, first of the same type. Date folders count as their parent. */
	private function siblings(array $senders, string $category): ?array {
		$key = json_encode([$senders, $category]);
		return array_key_exists($key, $this->siblings) ? $this->siblings[$key] : $this->siblings[$key] = $this->together($senders, $category);
	}

	private function together(array $senders, string $category): ?array {
		$q = $this->documents([], true);
		$rows = $q->select('kind', 'folder')->selectAlias($q->func()->count('*'), 'amount')
			->andWhere($q->expr()->in('sender', $q->createNamedParameter($senders, IQueryBuilder::PARAM_STR_ARRAY)))
			->groupBy('kind', 'folder')->executeQuery()->fetchAllAssociative();
		foreach (array_unique([$category, '']) as $kind) {
			$folders = [];
			foreach ($rows as $row) {
				if ($kind === '' || strtolower($row['kind']) === $kind) {
					$base = self::base($row['folder'])[0];
					$folders[$base] = ($folders[$base] ?? 0) + (int)$row['amount'];
				}
			}
			$most = max($folders ?: [0]);
			$path = (string)array_search($most, $folders, true);
			if ($most > 1 && $most > array_sum($folders) / 2 && $path !== '/' && $this->usable($path)) {
				return ['path' => $path, 'reason' => 'sender', 'sender' => count($senders) === 1 ? $senders[0] : '', 'amount' => $most, 'total' => array_sum($folders)];
			}
		}
		return null;
	}

	/** Folders to compare by name with the words in it and above it: those of the library and the subfolders of the inbox. Watched and date folders are no destinations. */
	private function candidates(bool $library, Folder $inbox): array {
		if (isset($this->names[$inbox->getId()])) {
			return $this->names[$inbox->getId()];
		}
		// ponytail: compares the first 5000 folders, search by word in the index if larger trees need it.
		$paths = $library ? $this->library->folders($this->uid, self::FOLDERS) : [];
		foreach ($inbox->getDirectoryListing() as $node) {
			if ($node instanceof Folder && !str_starts_with($node->getName(), '.')) {
				$paths[] = $this->relative($node);
			}
		}
		$names = [];
		foreach (array_diff(array_unique(array_map(fn (string $path) => self::base($path)[0], $paths)), $this->watched, ['/']) as $path) {
			$names[$path] = [self::words(basename($path)), self::words(dirname($path))];
		}
		return $this->names[$inbox->getId()] = $names;
	}

	/** The most frequent senders of filed documents. */
	private function frequent(): array {
		if ($this->senders !== null) {
			return $this->senders;
		}
		$q = $this->documents([], true);
		// ponytail: only the 200 most frequent senders are compared, page through them if large archives need more.
		return $this->senders = $q->select('sender')->andWhere($q->expr()->neq('sender', $q->createNamedParameter('')))
			->groupBy('sender')->orderBy($q->func()->count('*'), 'DESC')->setMaxResults(self::SENDERS)->executeQuery()->fetchFirstColumn();
	}

	/** Counts in the index. Returns whether any sender has enough documents, and the groups with a clear folder. */
	private function groups(): array {
		$senders = $this->frequent();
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
