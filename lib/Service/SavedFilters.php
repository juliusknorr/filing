<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\Config\IUserConfig;
use OCP\Lock\ILockingProvider;

/** Named searches of the document list, stored in the user's configuration. */
final class SavedFilters {
	private const MAX = 30;
	private const NAME = 64;
	private const SEARCH = 1000;
	// Filter keys of the document list with the longest value each of them accepts.
	private const FILTERS = ['sender' => 160, 'kind' => 160, 'date' => 10, 'tags' => 160, 'folder' => 4000, 'duplicates' => 1];

	public function __construct(private IUserConfig $config, private ILockingProvider $locks) {
	}

	/** @return list<array{id: string, name: string, search: string, filters: array<string, string>, oldest: bool}> */
	public function list(string $uid): array {
		// Lazy, so other requests of this user do not load the filters.
		return array_values($this->config->getValueArray($uid, 'filing', 'filters', [], true));
	}

	/** @return list<array{id: string, name: string, search: string, filters: array<string, string>, oldest: bool}> */
	public function named(string $uid, string $term): array {
		return array_values(array_filter($this->list($uid), fn (array $filter) => mb_stripos($filter['name'], $term) !== false));
	}

	/**
	 * Changes a single filter, so concurrent tabs keep each other's filters.
	 *
	 * @return ?array the new list, or null when nothing was changed
	 */
	public function change(string $uid, string $action, string $id = '', string $name = '',
		string $search = '', array $filters = [], bool $oldest = false): ?array {
		$name = trim((string)preg_replace('/\s+/u', ' ', $name));
		$key = 'filing/' . md5('filters/' . $uid);
		$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$this->config->clearCache($uid);
			$list = $this->list($uid);
			$position = array_search($id, array_column($list, 'id'), true);
			if ($action === 'delete') {
				if ($position === false) {
					return $list;
				}
				array_splice($list, $position, 1);
			} elseif (!preg_match('/^\P{Cc}{1,' . self::NAME . '}$/Du', $name) || self::taken($list, $name, $id)) {
				return null;
			} elseif ($action === 'rename' && $position !== false) {
				$list[$position]['name'] = $name;
			} elseif ($action === 'add' && count($list) < self::MAX && self::valid($search, $filters, $oldest)) {
				$list[] = ['id' => bin2hex(random_bytes(8)), 'name' => $name, 'search' => $search, 'filters' => $filters, 'oldest' => $oldest];
			} else {
				return null;
			}
			$this->config->setValueArray($uid, 'filing', 'filters', $list, true);
			return $list;
		} finally {
			$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private static function taken(array $list, string $name, string $id): bool {
		foreach ($list as $filter) {
			if ($filter['id'] !== $id && mb_strtolower($filter['name']) === mb_strtolower($name)) {
				return true;
			}
		}
		return false;
	}

	private static function valid(string $search, array $filters, bool $oldest): bool {
		foreach ($filters as $key => $value) {
			if (!isset(self::FILTERS[$key]) || !is_string($value) || $value === ''
				|| !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > self::FILTERS[$key]) {
				return false;
			}
		}
		return mb_check_encoding($search, 'UTF-8') && mb_strlen($search) <= self::SEARCH && ($search !== '' || $filters || $oldest);
	}
}
