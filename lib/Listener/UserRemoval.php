<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Listener;

use OCA\Filing\BackgroundJob\IndexLibrary;
use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Journal;
use OCA\Filing\Service\Library;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * Removes the extracted text, suggestions and history of a deleted account. Nextcloud removes its settings.
 *
 * @implements IEventListener<Event>
 */
final class UserRemoval implements IEventListener {
	public function __construct(private Library $library, private Journal $journal, private Classifier $classifier, private IJobList $jobs) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$uid = $event->getUser()->getUID();
			$this->jobs->remove(IndexLibrary::class, [$uid]);
			$this->library->forget($uid);
			$this->journal->forget($uid);
			$this->classifier->forget($uid);
		}
	}
}
