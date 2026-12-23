<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\BackgroundJob;

use OCA\Filing\Service\MailImport;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

final class ImportMessage extends QueuedJob {
	public function __construct(ITimeFactory $time, private MailImport $import) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		[$uid, $id, $message, $subscription] = $argument;
		$this->import->save($uid, $id, $message, null, $subscription);
	}
}
