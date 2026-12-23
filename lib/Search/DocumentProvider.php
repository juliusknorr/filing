<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Search;

use OCA\Filing\Service\Library;
use OCA\Filing\Service\SavedFilters;
use OCP\Files\IMimeTypeDetector;
use OCP\IL10N;
use OCP\IPreview;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/** Saved filters and documents of the library in Unified Search. */
final class DocumentProvider implements IProvider {
	public function __construct(private ?string $userId, private Library $library, private SavedFilters $saved, private IL10N $l10n,
		private IURLGenerator $url, private IPreview $previews, private IMimeTypeDetector $types) {
	}

	public function getId(): string {
		return 'filing';
	}

	public function getName(): string {
		return $this->l10n->t('Filing');
	}

	/** Without a library the provider is hidden, so clients do not even send a request. */
	public function getOrder(string $route, array $routeParameters): ?int {
		if ($this->userId === null || !$this->library->used($this->userId)) {
			return null;
		}
		return str_starts_with($route, 'filing.') ? -5 : 15;
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult {
		$uid = $user->getUID();
		$term = trim($query->getTerm());
		// Counts bytes. A single ASCII character matches nearly everything, but other scripts have words of one character.
		if (strlen($term) < 2 || !$this->library->used($uid)) {
			return SearchResult::complete($this->getName(), []);
		}
		// The cursor counts through the matching filters first and the documents after them.
		$cursor = max(0, (int)$query->getCursor());
		$limit = $query->getLimit();
		$filters = $this->saved->named($uid, $term);
		$entries = array_map($this->filter(...), array_slice($filters, $cursor, $limit));
		$offset = max(0, $cursor - count($filters));
		$left = $limit - count($entries);
		$page = $left > 0 ? $this->library->search($uid, $term, $offset, $left) : ['documents' => [], 'next' => $offset];
		array_push($entries, ...array_map($this->document(...), $page['documents']));
		return $page['next'] === null ? SearchResult::complete($this->getName(), $entries)
			: SearchResult::paginated($this->getName(), $entries, $left > 0 ? count($filters) + $page['next'] : $cursor + $limit);
	}

	private function filter(array $filter): SearchResultEntry {
		return new SearchResultEntry('', $filter['name'], $this->l10n->t('Saved filter'), $this->link('filter/' . $filter['id']),
			$this->url->getAbsoluteURL($this->url->imagePath('filing', 'app.svg')), true);
	}

	private function document(array $doc): SearchResultEntry {
		$name = basename($doc['path']);
		$type = $this->types->detectPath($name);
		$preview = $this->previews->isMimeSupported($type)
			? $this->url->linkToRouteAbsolute('core.Preview.getPreviewByFileId', ['fileId' => $doc['id'], 'x' => 64, 'y' => 64]) : '';
		return new SearchResultEntry($preview, $name, implode(' · ', array_filter([$doc['sender'] ?? '', $doc['kind'] ?? '', $doc['date'] ?? ''])),
			$this->link('document/' . $doc['id']), $this->url->getAbsoluteURL($this->types->mimeTypeIcon($type)));
	}

	/** Filing opens these links on load and when the hash changes. */
	private function link(string $target): string {
		return $this->url->linkToRouteAbsolute('filing.page.index') . '#' . $target;
	}
}
