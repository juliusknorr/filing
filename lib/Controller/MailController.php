<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\Service\MailAdapter;
use OCA\Filing\Service\MailImport;
use OCA\Filing\Service\MailStatus;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;

final class MailController extends Controller {
	public function __construct(IRequest $request, private string $userId, private IConfig $config, private MailStatus $mailStatus, private \OCP\BackgroundJob\IJobList $jobs, private MailAdapter $mail, private MailImport $import) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/mail')]
	public function action(int $id, string $action, int $box = 0, int $message = 0, array $selected = []): JSONResponse {
		$key = 'mail_' . $id;
		$uid = $this->userId;
		if ($action === 'disable') {
			$this->mailStatus->stop($uid, $id);
			return new JSONResponse([]);
		}
		if ($action === 'dismiss-failed') {
			$this->mailStatus->dismissFailed($uid, $id);
			return new JSONResponse(['pending' => isset($this->mailStatus->failures($uid)[$id])]);
		}
		if ($action === 'dismiss-skipped') {
			$this->mailStatus->dismissSkipped($uid, $id);
			return new JSONResponse([]);
		}
		try {
			if ($action === 'settings') {
				$active = (int)$this->config->getUserValue($uid, 'filing', $key);
				try {
					$this->import->folder($uid, $id);
					$boxes = $this->mail->boxes($uid);
					return new JSONResponse(['boxes' => $boxes, 'active' => $active]);
				} catch (\Throwable) {
					return new JSONResponse(['boxes' => [], 'active' => $active, 'unavailable' => true]);
				}
			}
			$this->import->folder($uid, $id);
			if ($action === 'retry') {
				$subscription = $this->config->getUserValue($uid, 'filing', $key);
				foreach ($this->mailStatus->failures($uid)[$id] ?? [] as $failedId => $state) {
					if ($state === 'failed' && $subscription !== '') {
						$this->mailStatus->record($uid, $id, $subscription, $failedId, 'retrying');
						$this->jobs->add(\OCA\Filing\BackgroundJob\ImportMessage::class, [$uid, $id, $failedId, $subscription]);
					}
				}
				return new JSONResponse([]);
			}
			if ($action === 'enable' && $box > 0 && in_array($box, array_column($this->mail->boxes($uid), 'id'), true)) {
				$this->config->setUserValue($uid, 'filing', $key, $box . ':' . bin2hex(random_bytes(12)));
				return new JSONResponse([]);
			}
			if ($action === 'preview') {
				$items = [];
				$skipped = [];
				foreach ($this->mail->parts($uid, $message) as $part) {
					if (isset($part['skipped'])) {
						$skipped[] = ['name' => $part['name'], 'reason' => $part['skipped']];
					} else {
						$items[$part['hash']] = ['name' => $part['name'], 'hash' => $part['hash']];
					}
				}
				return new JSONResponse(['items' => array_values($items), 'skipped' => $skipped]);
			}
			if ($action === 'import' && $selected) {
				return new JSONResponse(['count' => $this->import->save($uid, $id, $message, $selected)]);
			}
		} catch (\Throwable) {
			return new JSONResponse([], 503);
		}
		return new JSONResponse([], 400);
	}
}
