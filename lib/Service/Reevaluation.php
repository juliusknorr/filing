<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\IAppConfig;
use OCP\IConfig;

/** Evaluates processed documents again after an upgrade that changes the results, if the admin wants that. */
final class Reevaluation {
	public function __construct(private IConfig $config, private IAppConfig $appConfig, private Classifier $classifier, private Library $library) {
	}

	public function check(): void {
		// Workers can run for hours. They would miss changes by the admin or repeat what another worker did.
		$this->appConfig->clearCache();
		$this->compare('ai_revision', Classifier::REVISION, $this->classifier->again(...));
		$this->compare('text_revision', Library::REVISION, $this->library->again(...));
	}

	private function compare(string $key, int $current, \Closure $again): void {
		// Releases without this value had revision 1.
		if ((int)$this->config->getAppValue('filing', $key, '1') >= $current) {
			return;
		}
		if (filter_var($this->config->getAppValue('filing', 'reevaluate', '0'), FILTER_VALIDATE_BOOL)) {
			$again();
		}
		// Stored last, so an interrupted run starts over. Also without the option, so switching it on later does not repeat old upgrades.
		// An admin may have stored it as a number. Changing the type of an existing value fails.
		$this->config->deleteAppValue('filing', $key);
		$this->config->setAppValue('filing', $key, (string)$current);
	}
}
