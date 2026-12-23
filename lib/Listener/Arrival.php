<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Listener;

use OCA\Filing\BackgroundJob\FileArrival;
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
	public function __construct(private IConfig $config, private IUserSession $session, private IJobList $jobs, private LoggerInterface $logger) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof NodeCreatedEvent || !$event->getNode() instanceof File) {
			return;
		}
		try {
			$file = $event->getNode();
			$uid = $this->session->getUser()?->getUID();
			if (!$uid || $file->getOwner()?->getUID() !== $uid) {
				return;
			}
			$folder = $file->getParent()->getId();
			$rules = Rule::rules($this->config->getUserValue($uid, 'filing', 'rule_' . $folder));
			$rule = $rules ? Rule::select($rules, $file->getName()) : null;
			if ($rule) {
				$this->jobs->add(FileArrival::class, [$uid, $folder, $file->getId(), $file->getEtag(), $rule['generation']]);
			}
		} catch (\Throwable $error) {
			$this->logger->warning('Filing could not queue a document for review', ['exception' => $error]);
		}
	}
}
