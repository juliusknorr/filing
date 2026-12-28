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
use OCP\Lock\ILockingProvider;
use OCP\Share\IManager;
use OCP\SystemTag\ISystemTagObjectMapper;

final class Filer {
	public function __construct(private IRootFolder $root, private IConfig $config,
		private IManager $shares, private ISystemTagObjectMapper $mapper, private Tags $tags, private Extractor $extractor, private Journal $journal, private ILockingProvider $locks) {
	}

	public function privateNode(Node $node, Folder $home, string $uid): bool {
		if ($node->getOwner()?->getUID() !== $uid || $node->getMountPoint()->getMountPoint() !== $home->getMountPoint()->getMountPoint()) {
			return false;
		}
		$access = $this->shares->getAccessList($node);
		return isset($access['users']) && !array_diff($access['users'], [$uid])
			&& empty($access['remote']) && empty($access['public']) && empty($access['mail']);
	}

	// A null approval is reserved for the arrival job. An empty string only previews.
	public function process(string $uid, int $folderId, int $fileId, string $revision, ?string $generation, ?string $approval = null): array {
		$key = 'rule_' . $folderId;
		$raw = $this->config->getUserValue($uid, 'filing', $key);
		$home = $this->root->getUserFolder($uid);
		$file = $home->getFirstNodeById($fileId);
		if (!$file instanceof File) {
			return ['status' => 'blocked'];
		}
		if (($generation !== null && hash('sha256', $raw) !== $generation) || !$this->config->getUserValue($uid, 'filing', 'watch_' . $folderId)) {
			return ['status' => 'blocked'];
		}
		$rules = Rule::rules($raw);
		$text = null;
		$needsText = Rule::needsText($rules, $file->getName());
		if ($needsText) {
			if ($file->getParent()->getId() !== $folderId || $file->getEtag() !== $revision
				|| !$this->privateNode($file, $home, $uid) || $this->config->getAppValue('filing', 'pause_automatic', '0') === '1') {
				return ['status' => 'blocked'];
			}
			$read = $this->extractor->read($file);
			// A missing page could contain an excluded word or a second date.
			$text = $read && $read['complete'] ? $read['text'] : null;
			$file = $home->getFirstNodeById($fileId);
		}
		if ($needsText && !$text) {
			return ['status' => 'unreadable'];
		}
		if (!$file instanceof File || !($rule = Rule::select($rules, $file->getName(), $text))) {
			return ['status' => 'unmatched'];
		}
		$dest = $home->getFirstNodeById($rule['target']);
		if (!$file instanceof File || !$dest instanceof Folder || !$file->isDeletable() || !$dest->isCreatable()
			|| $file->getParent()->getId() !== $folderId || $file->getEtag() !== $revision
			|| !$this->privateNode($file, $home, $uid)
			|| !$this->privateNode($dest, $home, $uid) || $this->config->getUserValue($uid, 'filing', 'watch_' . $dest->getId())) {
			return ['status' => 'blocked'];
		}
		if (!$this->config->getSystemValueBool('filelocking.enabled', true) || $this->config->getAppValue('filing', 'pause_automatic', '0') === '1') {
			return ['status' => 'blocked'];
		}
		$name = Naming::render($rule['pattern'] ?? '', $text ?? '', $file->getName());
		$folders = Naming::folders($rule['grouping'] ?? '', $text ?? '');
		$tags = $rule['tags'] ?? [];
		if ($name === null || $folders === null) {
			return ['status' => 'fields'];
		}
		$labels = $this->tags->labels($uid, $tags);
		if ($labels === null) {
			return ['status' => 'blocked'];
		}
		$relative = implode('/', [...$folders, $name]);
		$path = $home->getRelativePath($dest->getPath() . '/' . $relative);
		$token = hash('sha256', serialize([$uid, $folderId, $fileId, $revision, $file->getPath(), $raw, $path, $labels]));
		if ($approval === '') {
			$parent = $dest;
			foreach ($folders as $segment) {
				if (!$parent->nodeExists($segment)) {
					break;
				}
				$parent = $parent->get($segment);
				if (!$parent instanceof Folder || !$parent->isCreatable() || !$this->privateNode($parent, $home, $uid)
					|| $this->config->getUserValue($uid, 'filing', 'watch_' . $parent->getId())) {
					return ['status' => 'blocked'];
				}
			}
			return ['status' => $dest->nodeExists($relative) ? 'collision' : 'ready', 'path' => $path,
				'token' => $token, 'tags' => $labels, 'conditions' => Rule::conditions($rule), 'match' => $rule['match'] ?? 'all'];
		}
		if ($approval !== null && $approval !== $token) {
			return ['status' => 'changed'];
		}
		// The database lock provider stores at most 64 characters.
		// Serialize creation of the same year/month folders across concurrent arrivals.
		$lock = 'filing/' . md5($dest->getPath());
		$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$current = $home->getFirstNodeById($fileId);
			if (!$current instanceof File || $current->getEtag() !== $revision || $current->getPath() !== $file->getPath()
				|| $home->getRelativePath($dest->getPath() . '/' . $relative) !== $path) {
				return ['status' => 'changed'];
			}
			foreach ($folders as $segment) {
				if ($this->config->getUserValue($uid, 'filing', $key) !== $raw) {
					return ['status' => 'blocked'];
				}
				$dest = $dest->nodeExists($segment) ? $dest->get($segment) : $dest->newFolder($segment);
				if (!$dest instanceof Folder || !$dest->isCreatable() || !$this->privateNode($dest, $home, $uid)
					|| $this->config->getUserValue($uid, 'filing', 'watch_' . $dest->getId())) {
					return ['status' => 'blocked'];
				}
			}
			$target = $dest->getPath() . '/' . $name;
			if ($dest->nodeExists($name) || $this->config->getUserValue($uid, 'filing', $key) !== $raw) {
				return ['status' => 'blocked'];
			}
			$id = $this->journal->begin($uid, $file, ltrim($home->getRelativePath($file->getPath()), '/'),
				ltrim($home->getRelativePath($target), '/'), 0, $approval === null);
			if (!$dest->nodeExists($name)) {
				$file->move($target);
				$this->journal->finish($uid, $id);
				if ($tags) {
					try {
						$this->mapper->assignTags((string)$fileId, 'files', array_map('strval', $tags));
					} catch (\Throwable $error) {
						if ($approval === null) {
							throw $error;
						}
						return ['status' => 'untagged'];
					}
				}
				return ['status' => 'filed'];
			}
			return ['status' => 'collision'];
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
