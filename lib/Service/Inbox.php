<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IDBConnection;

/** Documents that wait in the watched folders, or in one folder that was opened from Files. Read-only. */
final class Inbox {
	public const LIMIT = 500;

	public function __construct(private IRootFolder $root, private IConfig $config, private IDBConnection $db, private Classifier $classifier) {
	}

	/** Only direct children, the newest first. Null if the requested folder cannot be read. */
	public function list(string $uid, int $limit, string $path = ''): ?array {
		$home = $this->root->getUserFolder($uid);
		$folders = [];
		if ($path !== '') {
			try {
				$folders[] = $home->get($path);
			} catch (NotFoundException|NotPermittedException) {
				return null;
			}
			if (!$folders[0] instanceof Folder || !$folders[0]->isReadable()) {
				return null;
			}
		} else {
			foreach ($this->config->getUserKeys($uid, 'filing') as $key) {
				if (str_starts_with($key, 'watch_')) {
					$folders[] = $home->getFirstNodeById((int)substr($key, 6));
				}
			}
		}
		$rows = $this->waiting($uid, $home, $folders);
		$ids = array_slice(array_keys($rows), 0, max(1, min(self::LIMIT, $limit)));
		return ['documents' => array_map(fn (int $id) => $rows[$id], $ids), 'total' => count($rows),
			'proposals' => $ids ? $this->classifier->proposals($uid, $ids) : []];
	}

	/** IDs of all documents in a watched folder that AI did not get yet, the newest first. Failed ones are not tried again. */
	public function unsent(string $uid, int $folder): array {
		$home = $this->root->getUserFolder($uid);
		$ids = array_keys($this->waiting($uid, $home, [$home->getFirstNodeById($folder)]));
		foreach (array_chunk($ids, 1000) as $chunk) {
			$ids = array_diff($ids, array_map('intval', array_column($this->classifier->proposals($uid, $chunk), 'id')));
		}
		return array_values($ids);
	}

	private function waiting(string $uid, Folder $home, array $folders): array {
		// ponytail: lists every file of the folders on each change, page through the file cache if inboxes with 10,000s of files need it.
		$rows = $times = [];
		foreach ($folders as $folder) {
			foreach ($folder instanceof Folder && $folder->isReadable() ? $folder->getDirectoryListing() : [] as $node) {
				$name = $node->getName();
				if ($node instanceof File && $node->isReadable() && !str_starts_with($name, '.') && preg_match('/\.(pdf|png|jpe?g)$/iD', $name)) {
					$id = $node->getId();
					$rows[$id] = ['id' => (string)$id, 'basename' => $name, 'current' => ltrim($home->getRelativePath($node->getPath()), '/'), 'etag' => $node->getEtag()];
					$times[$id] = $node->getMTime();
				}
			}
		}
		foreach ($this->filed($uid, array_keys($rows)) as $entry) {
			$row = $rows[(int)$entry['file_id']];
			if ($entry['target_path'] === $row['current'] && $entry['revision'] === $row['etag']) {
				unset($rows[(int)$entry['file_id']], $times[(int)$entry['file_id']]);
			}
		}
		arsort($times);
		return array_replace($times, $rows);
	}

	/** The last action on each file, unless it was an undo. */
	private function filed(string $uid, array $ids): array {
		$found = [];
		foreach (array_chunk($ids, 1000) as $chunk) {
			$q = $this->db->getQueryBuilder();
			$latest = $q->selectAlias($q->func()->max('id'), 'latest')->from('filing_history')
				->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)))
				->andWhere($q->expr()->in('file_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($q->expr()->eq('phase', $q->createNamedParameter('done')))
				->groupBy('file_id')->executeQuery()->fetchFirstColumn();
			if ($latest) {
				$q = $this->db->getQueryBuilder();
				array_push($found, ...$q->select('file_id', 'target_path', 'revision')->from('filing_history')
					->where($q->expr()->in('id', $q->createNamedParameter(array_map('intval', $latest), IQueryBuilder::PARAM_INT_ARRAY)))
					->andWhere($q->expr()->eq('reverses', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
					->executeQuery()->fetchAllAssociative());
			}
		}
		return $found;
	}
}
