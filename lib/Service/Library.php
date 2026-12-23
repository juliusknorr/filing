<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;

final class Library {
	private const TABLE = 'filing_documents';

	public function __construct(private IDBConnection $db, private IRootFolder $root, private IConfig $config,
		private Filer $filer, private Extractor $extractor, private Tags $tags, private ILockingProvider $locks) {
	}

	private function query(string $uid, ?int $id = null) {
		$q = $this->db->getQueryBuilder();
		$q->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)));
		if ($id !== null) {
			$q->andWhere($q->expr()->eq('file_id', $q->createNamedParameter($id)));
		}
		return $q;
	}

	private function write(string $uid, int $id, array $values): void {
		$q = $this->query($uid, $id);
		$q->update(self::TABLE);
		foreach ($values as $key => $value) {
			$q->set($key, $q->createNamedParameter($value));
		}
		$q->executeStatement();
	}

	private function allowed(?Node $node, Folder $home, string $uid): bool {
		return $node && $node->isReadable() && $this->filer->privateNode($node, $home, $uid)
			&& ($node instanceof Folder || ($node instanceof File && preg_match('/\.(pdf|png|jpe?g)$/iD', $node->getName())));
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

	public function run(string $uid, string $action, int $id = 0, array $changes = [], string $revision = '', string $search = ''): array {
		$key = 'filing/index/' . $uid;
		$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			return $this->process($uid, $action, $id, $changes, $revision, $search);
		} finally {
			$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function process(string $uid, string $action, int $id, array $changes, string $revision, string $search): array {
		$home = $this->root->getUserFolder($uid);
		$settings = json_decode($this->config->getUserValue($uid, 'filing', 'library', '{}'), true)
			+ ['ids' => [], 'paused' => false, 'recursive' => true];
		if ($action === 'add') {
			$folder = $home->getFirstNodeById($id);
			if (!$folder instanceof Folder || !$this->allowed($folder, $home, $uid) || count($settings['ids']) >= 20) {
				return ['error' => true];
			}
			$settings['ids'][] = $id;
			$settings['ids'] = array_values(array_unique($settings['ids']));
		} elseif ($action === 'remove') {
			$settings['ids'] = array_values(array_diff($settings['ids'], [$id]));
		} elseif ($action === 'pause' || $action === 'resume') {
			$settings['paused'] = $action === 'pause';
		} elseif ($action === 'recursive' || $action === 'direct') {
			$settings['recursive'] = $action === 'recursive';
		}
		if (in_array($action, ['add', 'remove', 'pause', 'resume', 'recursive', 'direct'], true)) {
			$this->config->setUserValue($uid, 'filing', 'library', json_encode($settings, JSON_THROW_ON_ERROR));
		}
		$roots = [];
		foreach ($settings['ids'] as $rootId) {
			$folder = $home->getFirstNodeById($rootId);
			$roots[$rootId] = $folder instanceof Folder && $this->allowed($folder, $home, $uid)
				? '/' . trim($home->getRelativePath($folder->getPath()), '/') : null;
		}
		$rows = $this->query($uid)->select('file_id', 'revision', 'state', 'overrides')->from(self::TABLE)->orderBy('id')->executeQuery()->fetchAll();
		$known = array_fill_keys(array_column($rows, 'file_id'), true);
		$pending = 0;
		$queue = function (int $fileId) use (&$known, &$pending, $uid): void {
			if (isset($known[$fileId])) {
				return;
			}
			$q = $this->db->getQueryBuilder();
			$q->insert(self::TABLE)->values(['user_id' => $q->createNamedParameter($uid), 'file_id' => $q->createNamedParameter($fileId)])->executeStatement();
			$known[$fileId] = true;
			$pending++;
		};
		foreach (array_filter($roots) as $rootId => $path) {
			if (!isset($known[$rootId])) {
				$queue($rootId);
			}
		}
		$work = in_array($action, ['step', 'cron'], true) && !$settings['paused'];
		$budget = $action === 'cron' ? 8 : 2;
		$deadline = time() + 10;
		$visible = [];
		foreach ($rows as $row) {
			$fid = (int)$row['file_id'];
			$node = $home->getFirstNodeById($fid);
			$path = $node ? '/' . trim($home->getRelativePath($node->getPath()), '/') : '';
			if (!$this->allowed($node, $home, $uid) || !self::contains($roots, $path, $settings['recursive'])
				|| (!$settings['recursive'] && $node instanceof Folder && !isset($roots[$fid]))) {
				$this->query($uid, $fid)->delete(self::TABLE)->executeStatement();
				continue;
			}
			$etag = $node->getEtag();
			$dirty = $row['state'] === 'pending' || $row['revision'] !== $etag
				|| ($node instanceof Folder && in_array($action, ['recursive', 'add', 'rescan'], true))
				|| ($action === 'rescan' && $row['state'] === 'failed');
			if ($dirty) {
				if ($row['state'] !== 'pending') {
					$this->write($uid, $fid, ['state' => 'pending', 'body' => '', 'metadata' => '']);
				}
				if (!$work || $budget-- <= 0 || time() >= $deadline) {
					$pending++;
					continue;
				}
				if ($node instanceof Folder) {
					foreach ($node->getDirectoryListing() as $child) {
						if (!str_starts_with($child->getName(), '.') && ($settings['recursive'] || $child instanceof File)
							&& $this->allowed($child, $home, $uid)) {
							$queue($child->getId());
						}
					}
					$this->write($uid, $fid, ['revision' => $etag, 'state' => 'folder']);
					continue;
				}
				$result = $this->extractor->read($node, true);
				$text = $result['text'] ?? '';
				$meta = Naming::fields($text) + ['ocr' => $result['ocr'] ?? false, 'thumbnail' => $result['thumbnail'] ?? null];
				preg_match('/^\h*([^\r\n]*\pL[^\r\n]*)/mu', $text, $sender);
				$meta['sender'] = mb_substr(trim($sender[1] ?? ''), 0, 80);
				$meta['kind'] = match (true) {
					(bool)preg_match('/\b(invoice|rechnung|rechnungsnummer|rechnungsnr)\b/iu', $text) => 'Invoice',
					(bool)preg_match('/\b(receipt|quittung|kassenbon)\b/iu', $text) => 'Receipt',
					(bool)preg_match('/\b(contract|vertrag)\b/iu', $text) => 'Contract',
					default => 'Other',
				};
				$this->write($uid, $fid, ['revision' => $etag, 'state' => $text ? 'ready' : 'failed', 'body' => $text, 'metadata' => json_encode($meta, JSON_THROW_ON_ERROR)]);
			}
			if ($node instanceof File) {
				if ($action === 'edit' && $fid === $id && $etag === $revision && self::validChanges($changes)) {
					$this->write($uid, $fid, ['overrides' => json_encode($changes + (json_decode($row['overrides'] ?? '', true) ?? []), JSON_THROW_ON_ERROR)]);
					$saved = true;
				}
				$visible[$fid] = ['id' => $fid, 'path' => $path, 'revision' => $etag];
			}
		}
		$response = ['roots' => (object)$roots, 'paused' => $settings['paused'], 'recursive' => $settings['recursive'], 'pending' => $pending];
		if ($action === 'edit' && empty($saved)) {
			return ['error' => true];
		}
		if ($work) {
			return $response;
		}
		$documents = [];
		$q = $this->query($uid, $action === 'detail' ? $id : null);
		$q->select('file_id', 'metadata', 'overrides', 'state')->from(self::TABLE);
		if ($search !== '' || $action === 'detail') {
			$q->addSelect('body');
		}
		$cursor = $q->executeQuery();
		while ($row = $cursor->fetch()) {
			$fid = (int)$row['file_id'];
			if (!isset($visible[$fid]) || ($action === 'detail' && $fid !== $id)) {
				continue;
			}
			$meta = json_decode($row['metadata'], true) ?? [];
			$doc = (json_decode($row['overrides'] ?? '', true) ?? []) + $visible[$fid] + $meta;
			$doc['tags'] = $this->tags->visible($uid, $fid);
			$doc['failed'] = $row['state'] === 'failed';
			if ($action === 'detail') {
				$doc['text'] = $row['body'];
			}
			if ($search !== '' && !str_contains(mb_strtolower(implode(' ', [$doc['path'], $doc['sender'] ?? '', $doc['number'] ?? '', implode(' ', $doc['tags']), $row['body']])), mb_strtolower($search))) {
				continue;
			}
			$documents[] = $doc;
		}
		$cursor->closeCursor();
		return $response + ['documents' => $documents];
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
