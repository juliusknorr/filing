<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Listener;

use OCA\Filing\BackgroundJob\FileArrival;
use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Rule;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\File;
use OCP\IConfig;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/** @implements IEventListener<NodeCreatedEvent> */
final class Arrival implements IEventListener {
	public function __construct(private IConfig $config, private IUserSession $session, private IJobList $jobs, private LoggerInterface $logger, private Classifier $classifier) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof NodeCreatedEvent || !$event->getNode() instanceof File) {
			return;
		}
		$uid = $this->session->getUser()?->getUID();
		if ($uid) {
			$this->queue($uid, $event->getNode());
		}
	}

	/** Cron has no session user, so background imports call this directly. */
	public function queue(string $uid, File $file): void {
		try {
			if ($file->getOwner()?->getUID() !== $uid) {
				return;
			}
			$folder = $file->getParent()->getId();
			$rules = Rule::rules($raw = $this->config->getUserValue($uid, 'filing', 'rule_' . $folder));
			if (Rule::needsText($rules, $file->getName()) || Rule::select($rules, $file->getName())) {
				$this->jobs->add(FileArrival::class, [$uid, $folder, $file->getId(), $file->getEtag(), hash('sha256', $raw)]);
			} elseif (preg_match('/\.(pdf|png|jpe?g)$/iD', $file->getName())) {
				$this->classifier->arrived($uid, $file);
			}
		} catch (\Throwable $error) {
			$this->logger->warning('Filing could not queue a document for review', ['exception' => $error]);
		}
	}
}
