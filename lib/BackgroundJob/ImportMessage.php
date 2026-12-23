<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\BackgroundJob;

use OCA\Filing\Service\MailImport;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\BackgroundJob\IJobList;
use OCA\Filing\Service\MailStatus;
use Psr\Log\LoggerInterface;

final class ImportMessage extends QueuedJob {
	private const DELAYS = [60, 300, 1800];

	public function __construct(ITimeFactory $time, private MailImport $import, private IJobList $jobs, private MailStatus $status, private LoggerInterface $logger) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		[$uid, $id, $message, $subscription] = $argument;
		$attempt = $argument[4] ?? 0;
		try {
			$this->status->begin($uid, $id, $subscription, $message);
			$this->import->save($uid, $id, $message, null, $subscription);
		} catch (\Throwable $e) {
			$this->status->record($uid, $id, $subscription, $message, 'failed');
			$this->logger->warning('Mail import failed', ['exception' => $e, 'attempt' => $attempt + 1]);
			if (isset(self::DELAYS[$attempt])) {
				$this->jobs->scheduleAfter(self::class, $this->time->getTime() + self::DELAYS[$attempt], [$uid, $id, $message, $subscription, $attempt + 1]);
				$this->status->record($uid, $id, $subscription, $message, 'retrying');
			}
			return;
		}
		$this->status->record($uid, $id, $subscription, $message, null);
	}
}
