<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\Service\MailAdapter;
use OCA\Filing\Service\MailImport;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;

final class MailController extends Controller {
	public function __construct(IRequest $request, private string $userId, private IConfig $config, private MailAdapter $mail, private MailImport $import) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/mail')]
	public function action(int $id, string $action, int $box = 0, int $message = 0, array $selected = []): JSONResponse {
		$key = 'mail_' . $id;
		$uid = $this->userId;
		if ($action === 'disable') {
			$this->config->deleteUserValue($uid, 'filing', $key);
			return new JSONResponse([]);
		}
		try {
			$this->import->folder($uid, $id);
			if ($action === 'settings') {
				return new JSONResponse(['boxes' => $this->mail->boxes($uid), 'active' => (int)$this->config->getUserValue($uid, 'filing', $key)]);
			}
			if ($action === 'enable' && $box > 0 && in_array($box, array_column($this->mail->boxes($uid), 'id'), true)) {
				$this->config->setUserValue($uid, 'filing', $key, $box . ':' . bin2hex(random_bytes(12)));
				return new JSONResponse([]);
			}
			if ($action === 'preview') {
				$items = [];
				foreach ($this->mail->parts($uid, $message) as $part) {
					$items[$part['hash']] = ['name' => $part['name'], 'hash' => $part['hash']];
				}
				return new JSONResponse(array_values($items));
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
