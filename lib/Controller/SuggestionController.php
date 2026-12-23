<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\Service\Suggestions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

final class SuggestionController extends Controller {
	public function __construct(IRequest $request, private string $userId, private Suggestions $suggestions) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/suggestions')]
	public function index(int $id, array $skip = []): JSONResponse {
		$result = $this->suggestions->find($this->userId, $id, $skip);
		return $result ? $this->respond($result) : new JSONResponse([], 409);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/suggestions/check')]
	public function check(int $id, string $sender, string $kind, array $words, array $excludes = [], string $pattern = ''): JSONResponse {
		return $this->respond(['suggestion' => $this->suggestions->check($this->userId, $id, $sender, $kind, $words, $excludes, $pattern)]);
	}

	private function respond(array $data): JSONResponse {
		$response = new JSONResponse($data);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}
}
