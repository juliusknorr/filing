<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\IUserManager;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;

final class Tags {
	public function __construct(private ISystemTagManager $manager, private IUserManager $users, private ISystemTagObjectMapper $mapper) {
	}

	public function visible(string $uid, int $fileId): array {
		return array_values($this->names($uid, $this->assigned([$fileId])[$fileId] ?? []));
	}

	/** @return array<int, list<string>> tag IDs by file ID */
	public function assigned(array $fileIds): array {
		return $fileIds ? $this->mapper->getTagIdsForObjects(array_map('strval', $fileIds), 'files') : [];
	}

	/** @return array<int, string> names of the existing tags the user may see */
	public function names(string $uid, array $ids): array {
		$user = $this->users->get($uid);
		$ids = array_values(array_unique($ids));
		$names = [];
		foreach ($user ? array_chunk($ids, 1000) : [] as $chunk) {
			try {
				$tags = $this->manager->getTagsByIds($chunk);
			} catch (TagNotFoundException $error) {
				$chunk = array_values(array_diff($chunk, $error->getMissingTags()));
				$tags = $chunk ? $this->manager->getTagsByIds($chunk) : [];
			}
			foreach ($tags as $id => $tag) {
				if ($tag->isUserVisible() && $this->manager->canUserSeeTag($tag, $user)) {
					$names[$id] = $tag->getName();
				}
			}
		}
		return $names;
	}

	public function labels(string $uid, array $ids): ?array {
		if (!$ids) {
			return [];
		}
		if (!array_is_list($ids) || count($ids) > 10) {
			return null;
		}
		foreach ($ids as $id) {
			if (!is_int($id) || $id < 1) {
				return null;
			}
		}
		$user = $this->users->get($uid);
		if (!$user) {
			return null;
		}
		$labels = [];
		try {
			foreach ($this->manager->getTagsByIds(array_map('strval', $ids), $user) as $tag) {
				if (!$tag->isUserVisible() || !$this->manager->canUserAssignTag($tag, $user)) {
					return null;
				}
				$labels[] = $tag->getName();
			}
		} catch (TagNotFoundException) {
			return null;
		}
		return count($labels) === count($ids) ? $labels : null;
	}
}
