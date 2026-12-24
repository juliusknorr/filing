<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Filing\AppInfo;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\Filing\Listener\FilesListener;
use OCA\Filing\Listener\Arrival;
use OCA\Filing\Listener\LibraryChange;
use OCA\Filing\Listener\ProposalChange;
use OCA\Filing\Listener\UserRemoval;
use OCA\Filing\Search\DocumentProvider;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeTouchedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\SystemTag\TagAssignedEvent;
use OCP\SystemTag\TagUnassignedEvent;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\User\Events\UserDeletedEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * The app's entry point. Nextcloud instantiates this class for every request that
 * touches the app, so keep it cheap: register things here, do not do work here.
 */
class Application extends App implements IBootstrap {
	public const APP_ID = 'filing';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	/**
	 * Register services, listeners, middlewares. Runs on every request; must not
	 * query the database or use \OC::$server.
	 */
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(\OCA\Mail\Events\NewMessagesSynchronized::class, \OCA\Filing\Listener\MailSync::class);
		$context->registerEventListener(NodeCreatedEvent::class, Arrival::class);
		foreach ([NodeCreatedEvent::class, NodeWrittenEvent::class, NodeTouchedEvent::class, NodeRenamedEvent::class, NodeDeletedEvent::class,
			ShareCreatedEvent::class, ShareDeletedEvent::class, TagAssignedEvent::class, TagUnassignedEvent::class] as $event) {
			$context->registerEventListener($event, LibraryChange::class);
		}
		foreach ([TaskSuccessfulEvent::class, TaskFailedEvent::class, NodeWrittenEvent::class, NodeRenamedEvent::class, NodeDeletedEvent::class] as $event) {
			$context->registerEventListener($event, ProposalChange::class);
		}
		$context->registerEventListener(UserDeletedEvent::class, UserRemoval::class);
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, FilesListener::class);
		$context->registerSearchProvider(DocumentProvider::class);
	}

	/**
	 * Runs after registration, when the DI container is ready. Use it for work that
	 * needs services; still keep it light.
	 */
	public function boot(IBootContext $context): void {
	}
}
