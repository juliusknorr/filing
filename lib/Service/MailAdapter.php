<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCA\Mail\Service\AccountService;
use OCA\Mail\Service\MailManager;
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\Server;

final class MailAdapter {
	public function __construct(private IAppManager $apps, private IUserManager $users) {}

	private function check(string $uid): void {
		$user = $this->users->get($uid);
		if (!$user || !$this->apps->isEnabledForUser('mail', $user)) {
			throw new \RuntimeException('Mail unavailable');
		}
	}

	public function boxes(string $uid): array {
		$this->check($uid);
		$result = [];
		foreach (Server::get(AccountService::class)->findByUserId($uid) as $account) {
			foreach (Server::get(MailManager::class)->getMailboxes($account) as $box) {
				$result[] = ['id' => $box->getId(), 'label' => $account->getEmail() . ' · ' . $box->getName()];
			}
		}
		return $result;
	}

	public function parts(string $uid, int $message, ?int $expected = null): iterable {
		$this->check($uid);
		$mail = Server::get(MailManager::class);
		$item = $mail->getMessage($uid, $message);
		$box = $mail->getMailbox($uid, $item->getMailboxId());
		if ($expected !== null && $expected !== (int)$box->getId()) {
			return;
		}
		$account = Server::get(AccountService::class)->find($uid, $box->getAccountId());
		foreach ($mail->getMailAttachments($account, $box, $item) as $part) {
			if (strtolower($part->disposition ?? '') === 'inline' || ($part->contentId && !$part->disposition)) {
				continue;
			}
			$name = (string)$part->getName();
			$data = $part->getContent();
			if (MailImport::accepts($name, $data)) {
				yield ['name' => $name, 'hash' => hash('sha256', $data), 'data' => $data];
			}
		}
	}
}
