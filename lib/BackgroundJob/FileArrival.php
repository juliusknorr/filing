<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\BackgroundJob;

use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Filer;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

final class FileArrival extends QueuedJob {
	public function __construct(ITimeFactory $time, private Filer $filer, private Classifier $classifier) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		[$uid, $folder, $file] = $argument;
		// Only documents that no rule can file are suggested by AI, if the folder opted in.
		if (in_array($this->filer->process(...$argument)['status'], ['unmatched', 'fields', 'unreadable'], true)) {
			$this->classifier->queue($uid, $folder, [$file]);
		}
	}
}
