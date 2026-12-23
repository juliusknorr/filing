<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Listener;

use OCA\Filing\BackgroundJob\ImportMessage;
use OCA\Mail\Events\NewMessagesSynchronized;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

final class MailSync implements IEventListener {
	public function __construct(private IConfig $config, private IJobList $jobs, private LoggerInterface $logger) {}

	public function handle(Event $event): void {
		if (!$event instanceof NewMessagesSynchronized) {
			return;
		}
		try {
			$uid = $event->getAccount()->getUserId();
			foreach ($this->config->getUserKeys($uid, 'filing') as $key) {
				if (!str_starts_with($key, 'mail_')) {
					continue;
				}
				$value = $this->config->getUserValue($uid, 'filing', $key);
				if ((int)$value !== (int)$event->getMailbox()->getId()) {
					continue;
				}
				foreach ($event->getMessages() as $message) {
					$this->jobs->add(ImportMessage::class, [$uid, (int)substr($key, 5), (int)$message->getId(), $value]);
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not queue Filing import', ['exception' => $e]);
		}
	}
}
