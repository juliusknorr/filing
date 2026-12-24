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

	public static function compatible(): bool {
		$methods = [
			\OCA\Mail\Events\NewMessagesSynchronized::class => ['getAccount' => 0, 'getMailbox' => 0, 'getMessages' => 0],
			AccountService::class => ['findByUserId' => 1, 'find' => 2],
			MailManager::class => ['getMailboxes' => 1, 'getMailbox' => 2, 'getMessage' => 2, 'getMailAttachments' => 3],
			\OCA\Mail\Attachment::class => ['getContent' => 0, 'getName' => 0, 'getType' => 0],
		];
		foreach ($methods as $class => $calls) {
			foreach ($calls as $name => $count) {
				if (!method_exists($class, $name)) {
					return false;
				}
				$method = new \ReflectionMethod($class, $name);
				if (!$method->isPublic() || $method->getNumberOfRequiredParameters() > $count || $method->getNumberOfParameters() < $count) {
					return false;
				}
			}
		}
		foreach (['contentId', 'disposition'] as $name) {
			if (!property_exists(\OCA\Mail\Attachment::class, $name) || !(new \ReflectionProperty(\OCA\Mail\Attachment::class, $name))->isPublic()) {
				return false;
			}
		}
		return true;
	}

	private function check(string $uid): void {
		$user = $this->users->get($uid);
		if (!$user || !$this->apps->isEnabledForUser('mail', $user) || !self::compatible()) {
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
			$name = (string)$part->getName();
			$inline = strtolower($part->disposition ?? '') === 'inline' || ($part->contentId && !$part->disposition);
			// Some mail clients send documents inline. Other inline parts are logos and similar.
			if ($inline && strtolower($part->getType()) !== 'application/pdf' && !preg_match('/\.pdf$/iD', $name)) {
				continue;
			}
			if (preg_match('/\.(p7s|asc)$/iD', $name)) {
				continue; // Signatures of signed mail are not documents.
			}
			$data = $part->getContent();
			if ($reason = MailImport::rejection($name, $data)) {
				yield ['name' => mb_substr(mb_scrub($name), 0, 120), 'skipped' => $reason];
			} else {
				yield ['name' => $name, 'hash' => hash('sha256', $data), 'data' => $data];
			}
		}
	}
}
