<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\IConfig;

final class MailStatus {
	public function __construct(private IConfig $config) {}

	public function record(string $uid, int $id, string $subscription, int $message, ?string $state): void {
		$key = "mailfail_{$id}_{$message}";
		if ($subscription !== $this->config->getUserValue($uid, 'filing', 'mail_' . $id)) {
			return;
		}
		if ($state === null) {
			$this->config->deleteUserValue($uid, 'filing', $key);
		} else {
			$this->config->setUserValue($uid, 'filing', $key, $subscription . '/' . $state);
		}
	}

	public function failures(string $uid): array {
		$result = [];
		foreach ($this->config->getUserKeys($uid, 'filing') as $key) {
			if (!str_starts_with($key, 'mailfail_')) {
				continue;
			}
			[, $id, $message] = explode('_', $key);
			[$subscription, $state] = explode('/', $this->config->getUserValue($uid, 'filing', $key) . '/');
			if ($subscription !== '' && $subscription === $this->config->getUserValue($uid, 'filing', 'mail_' . $id)) {
				$result[$id][$message] = $state;
			}
		}
		return $result;
	}

	public function stop(string $uid, int $id): void {
		$this->config->deleteUserValue($uid, 'filing', 'mail_' . $id);
		foreach ($this->config->getUserKeys($uid, 'filing') as $key) {
			if (str_starts_with($key, "mailfail_{$id}_")) {
				$this->config->deleteUserValue($uid, 'filing', $key);
			}
		}
	}
}
