<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\Service\Inbox;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

final class InboxController extends Controller {
	public function __construct(IRequest $request, private string $userId, private Inbox $inbox) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/inbox')]
	public function index(int $limit = 50, string $path = '', bool $unsent = false): JSONResponse {
		$list = $this->inbox->list($this->userId, $limit, $path, $unsent);
		$response = new JSONResponse($list ?? [], $list === null ? 404 : 200);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}
}
