<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCA\Filing\Listener\Arrival;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

final class MailImport {
	public function __construct(private IConfig $config, private IRootFolder $root, private ILockingProvider $locks, private MailAdapter $mail, private MailStatus $status, private Arrival $arrival) {}

	private const MAX_SIZE = 20 * 1024 * 1024;

	/** Why an attachment cannot be imported, or null if it can. */
	public static function rejection(string $name, string $data): ?string {
		return strlen($data) > self::MAX_SIZE ? 'size' : (self::accepts($name, $data) ? null : 'type');
	}

	private static function accepts(string $name, string $data): bool {
		if (strlen($name) > 240 || preg_match('~[\x00-\x1f/\\\\]|^\.~', $name)) {
			return false;
		}
		$type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
		return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
			'pdf' => $type === 'application/pdf',
			'jpg', 'jpeg' => $type === 'image/jpeg',
			'png' => $type === 'image/png',
			default => false,
		};
	}

	public function folder(string $uid, int $id): Folder {
		$folder = $this->root->getUserFolder($uid)->getFirstNodeById($id);
		if (!$this->config->getUserValue($uid, 'filing', 'watch_' . $id) || !$folder instanceof Folder || !$folder->isReadable() || !$folder->isCreatable()) {
			throw new \RuntimeException('Inbox unavailable');
		}
		return $folder;
	}

	public function save(string $uid, int $id, int $message, ?array $selected, ?string $subscription = null): int {
		$count = 0;
		$skipped = [];
		$box = null;
		if ($subscription !== null) {
			if ($subscription === '' || $subscription !== $this->config->getUserValue($uid, 'filing', 'mail_' . $id)) {
				return 0;
			}
			$box = (int)$subscription;
		}
		$this->folder($uid, $id);
		foreach ($this->mail->parts($uid, $message, $box) as $part) {
			if (isset($part['skipped'])) {
				$skipped[] = ['name' => $part['name'], 'reason' => $part['skipped']];
				continue;
			}
			if ($selected !== null && !in_array($part['hash'], $selected, true)) {
				continue;
			}
			$key = 'import_' . rtrim(base64_encode(hash('sha256', $id . ':' . $part['hash'], true)), '=');
			$lock = 'filing/' . hash('sha256', $uid . '/' . $id);
			$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
			try {
				if ($this->config->getUserValue($uid, 'filing', $key)) {
					continue;
				}
				if ($subscription !== null && $subscription !== $this->config->getUserValue($uid, 'filing', 'mail_' . $id)) {
					break;
				}
				$folder = $this->folder($uid, $id);
				$file = $folder->newFile($folder->getNonExistingName($part['name']), $part['data']);
				$this->config->setUserValue($uid, 'filing', $key, '1');
				$count++;
				if ($subscription !== null) {
					$this->arrival->queue($uid, $file);
				}
			} finally {
				$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
			}
		}
		if ($subscription !== null && $skipped) {
			$this->status->skip($uid, $id, $subscription, $skipped);
		}
		return $count;
	}
}
