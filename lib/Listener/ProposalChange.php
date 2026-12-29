<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Listener;

use OCA\Filing\Service\Classifier;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\FileInfo;
use OCP\IConfig;
use OCP\TaskProcessing\Events\AbstractTaskProcessingEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Stores answers of the AI provider and forgets suggestions when their file changes, moves or goes away.
 *
 * @implements IEventListener<Event>
 */
final class ProposalChange implements IEventListener {
	public function __construct(private ContainerInterface $container, private IConfig $config, private LoggerInterface $logger) {
	}

	public function handle(Event $event): void {
		try {
			// Runs for every file and task on the server. Most of them are not ours.
			if ($event instanceof AbstractTaskProcessingEvent ? $event->getTask()->getAppId() !== 'filing' : $this->config->getAppValue('filing', 'ai_used') === '') {
				return;
			}
			$classifier = $this->container->get(Classifier::class);
			if ($event instanceof AbstractTaskProcessingEvent) {
				$classifier->answered($event->getTask(), $event instanceof TaskSuccessfulEvent);
			} elseif ($event instanceof NodeRenamedEvent) {
				$node = $event->getTarget();
				if ($node->getType() === FileInfo::TYPE_FILE) {
					// Only documents that came from another folder are new here.
					$arrived = dirname($event->getSource()->getPath()) !== dirname($node->getPath()) && preg_match('/\.(pdf|png|jpe?g)$/iD', $node->getName());
					$classifier->moved($node->getId(), $node->getParent()->getId(), $arrived ? explode('/', $node->getPath())[1] ?? '' : '');
				}
			} elseif ($event instanceof NodeDeletedEvent) {
				$node = $event->getNode();
				$node->getType() === FileInfo::TYPE_FILE ? $classifier->outdated($node->getId(), true) : $classifier->removed(explode('/', $node->getPath())[1] ?? '');
			} elseif ($event instanceof NodeWrittenEvent && $event->getNode()->getType() === FileInfo::TYPE_FILE) {
				$classifier->outdated($event->getNode()->getId(), false);
			}
		} catch (\Throwable $error) {
			$this->logger->warning('Filing could not update an AI suggestion', Classifier::reason($error));
		}
	}
}
