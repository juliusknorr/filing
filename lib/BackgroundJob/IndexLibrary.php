<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\BackgroundJob;

use OCA\Filing\Service\Library;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class IndexLibrary extends TimedJob {
	public function __construct(ITimeFactory $time, private Library $library) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	protected function run($argument): void {
		$this->library->work($argument[0], 120, true);
	}
}
