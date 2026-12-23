<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\BackgroundJob;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;

final class Monitor extends TimedJob {
	public function __construct(ITimeFactory $time, private IConfig $config, private IRootFolder $root, private IJobList $jobs) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	protected function run($argument): void {
		[$uid, $id] = $argument;
		$key = 'watch_' . $id;
		$previous = $this->config->getUserValue($uid, 'filing', $key);
		if ($previous === '') {
			$this->jobs->remove(self::class, $argument);
			return;
		}
		$folder = $this->root->getUserFolder($uid)->getFirstNodeById($id);
		if (!$folder instanceof Folder || !$folder->isReadable()) {
			return;
		}
		// Track the folder revision without enumerating every file on each cron run.
		$watch = json_decode($previous, true, flags: JSON_THROW_ON_ERROR);
		$etag = $folder->getEtag();
		if ($watch['checked'] !== $etag) {
			$watch['checked'] = $etag;
			$this->config->setUserValue($uid, 'filing', $key, json_encode($watch, JSON_THROW_ON_ERROR), $previous);
		}
	}
}
