<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\BackgroundJob;

use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Inbox;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;

/** Queues the documents that were in a folder before it opted in to AI. */
final class Backlog extends QueuedJob {
	public function __construct(ITimeFactory $time, private Inbox $inbox, private Classifier $classifier, private IJobList $jobs) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		[$uid, $folder] = $argument;
		$files = $this->inbox->unsent($uid, $folder);
		$added = $files ? $this->classifier->queue($uid, $folder, $files, backlog: true) : null;
		// Null without an opt-in. The queue of an account is limited, the rest follows when there is room again.
		if ($added !== null && $added < count($files)) {
			$this->jobs->scheduleAfter(self::class, $this->time->getTime() + 86400, $argument);
		}
	}
}
