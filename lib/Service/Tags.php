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
		$user = $this->users->get($uid);
		$ids = $this->mapper->getTagIdsForObjects([(string)$fileId], 'files')[$fileId] ?? [];
		$labels = [];
		if ($ids && $user) {
			foreach ($this->manager->getTagsByIds($ids, $user) as $tag) {
				if ($tag->isUserVisible() && $this->manager->canUserSeeTag($tag, $user)) {
					$labels[] = $tag->getName();
				}
			}
		}
		return $labels;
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
