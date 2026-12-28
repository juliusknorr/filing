<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\BackgroundJob;

use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Reevaluation;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class Classify extends TimedJob {
	public function __construct(ITimeFactory $time, private Classifier $classifier, private Reevaluation $reevaluation) {
		parent::__construct($time);
		// Below five minutes, so a five-minute cron does not skip every other run.
		$this->setInterval(240);
	}

	protected function run($argument): void {
		$this->reevaluation->check();
		$this->classifier->work(120);
	}
}
