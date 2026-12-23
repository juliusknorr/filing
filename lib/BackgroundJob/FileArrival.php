<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\BackgroundJob;

use OCA\Filing\Service\Extractor;
use OCA\Filing\Service\Journal;
use OCA\Filing\Service\Naming;
use OCA\Filing\Service\Rule;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Share\IManager;

final class FileArrival extends QueuedJob {
	public function __construct(ITimeFactory $time, private IRootFolder $root, private IConfig $config,
		private IManager $shares, private Extractor $extractor, private Journal $journal, private ILockingProvider $locks) {
		parent::__construct($time);
	}

	private function privateNode(Node $node, Folder $home, string $uid): bool {
		if ($node->getOwner()?->getUID() !== $uid || $node->getMountPoint()->getMountPoint() !== $home->getMountPoint()->getMountPoint()) {
			return false;
		}
		$access = $this->shares->getAccessList($node);
		return isset($access['users']) && !array_diff($access['users'], [$uid])
			&& empty($access['remote']) && empty($access['public']) && empty($access['mail']);
	}

	protected function run($argument): void {
		[$uid, $folderId, $fileId, $revision, $generation] = $argument;
		$key = 'rule_' . $folderId;
		$raw = $this->config->getUserValue($uid, 'filing', $key);
		$home = $this->root->getUserFolder($uid);
		$file = $home->getFirstNodeById($fileId);
		if (!$file instanceof File) {
			return;
		}
		if (hash('sha256', $raw) !== $generation || !$this->config->getUserValue($uid, 'filing', 'watch_' . $folderId)) {
			return;
		}
		$rules = Rule::rules($raw);
		$text = null;
		if (Rule::needsText($rules)) {
			if ($file->getParent()->getId() !== $folderId || $file->getEtag() !== $revision
				|| !$this->privateNode($file, $home, $uid) || $this->config->getAppValue('filing', 'pause_automatic', '0') === '1') {
				return;
			}
			$text = $this->extractor->read($file)['text'] ?? null;
			$file = $home->getFirstNodeById($fileId);
		}
		if (!$file instanceof File || !($rule = Rule::select($rules, $file->getName(), $text))) {
			return;
		}
		$dest = $home->getFirstNodeById($rule['target']);
		if (!$file instanceof File || !$dest instanceof Folder || !$file->isDeletable() || !$dest->isCreatable()
			|| $file->getParent()->getId() !== $folderId || $file->getEtag() !== $revision
			|| !$this->privateNode($file, $home, $uid)
			|| !$this->privateNode($dest, $home, $uid) || $this->config->getUserValue($uid, 'filing', 'watch_' . $dest->getId())) {
			return;
		}
		if (!$this->config->getSystemValueBool('filelocking.enabled', true) || $this->config->getAppValue('filing', 'pause_automatic', '0') === '1') {
			return;
		}
		$name = Naming::render($rule['pattern'] ?? '', $text ?? '', $file->getName());
		if ($name === null) {
			return;
		}
		$target = $dest->getPath() . '/' . $name;
		// Serialize Filing jobs for this destination. Node::move takes its own storage locks.
		$lock = 'filing/' . hash('sha256', $target);
		$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			if ($dest->nodeExists($name) || $this->config->getUserValue($uid, 'filing', $key) !== $raw) {
				return;
			}
			$id = $this->journal->begin($uid, $file, ltrim($home->getRelativePath($file->getPath()), '/'),
				ltrim($home->getRelativePath($target), '/'), 0, true);
			if (!$dest->nodeExists($name)) {
				$file->move($target);
				$this->journal->finish($uid, $id);
			}
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
