<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

final class MailImport {
	public function __construct(private IConfig $config, private IRootFolder $root, private ILockingProvider $locks, private MailAdapter $mail) {}

	public static function accepts(string $name, string $data): bool {
		if (strlen($data) > 20 * 1024 * 1024 || strlen($name) > 240 || preg_match('~[\x00-\x1f/\\\\]|^\.~', $name)) {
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
		$box = null;
		if ($subscription !== null) {
			if ($subscription === '' || $subscription !== $this->config->getUserValue($uid, 'filing', 'mail_' . $id)) {
				return 0;
			}
			$box = (int)$subscription;
		}
		$this->folder($uid, $id);
		foreach ($this->mail->parts($uid, $message, $box) as $part) {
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
				$folder->newFile($folder->getNonExistingName($part['name']), $part['data']);
				$this->config->setUserValue($uid, 'filing', $key, '1');
				$count++;
			} finally {
				$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
			}
		}
		return $count;
	}
}
