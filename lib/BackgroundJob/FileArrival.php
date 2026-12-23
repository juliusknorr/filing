<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\BackgroundJob;

use OCA\Filing\Service\Filer;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

final class FileArrival extends QueuedJob {
	public function __construct(ITimeFactory $time, private Filer $filer) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		$this->filer->process(...$argument);
	}
}
