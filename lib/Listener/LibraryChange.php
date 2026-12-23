<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Listener;

use OCA\Filing\Service\Library;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\AbstractNodeEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\SystemTag\TagAssignedEvent;
use OCP\SystemTag\TagUnassignedEvent;
use Psr\Log\LoggerInterface;

/**
 * Only queues index rows. The worker verifies each one, so a repeated or needless mark is harmless.
 *
 * @implements IEventListener<Event>
 */
final class LibraryChange implements IEventListener {
	public function __construct(private Library $library, private LoggerInterface $logger) {
	}

	public function handle(Event $event): void {
		try {
			if ($event instanceof NodeRenamedEvent) {
				$this->library->touch($event->getTarget(), $event->getSource()->getPath());
			} elseif ($event instanceof NodeDeletedEvent) {
				$this->library->touch($event->getNode(), $event->getNode()->getPath());
			} elseif ($event instanceof AbstractNodeEvent) {
				$this->library->touch($event->getNode());
			} elseif ($event instanceof ShareCreatedEvent || $event instanceof ShareDeletedEvent) {
				$this->library->touch($node = $event->getShare()->getNode(), $node->getPath());
			} elseif (($event instanceof TagAssignedEvent || $event instanceof TagUnassignedEvent) && $event->getObjectType() === 'files') {
				$this->library->retag($event->getObjectIds());
			}
		} catch (\Throwable $error) {
			$this->logger->warning('Filing could not queue a library change', ['exception' => $error]);
		}
	}
}
