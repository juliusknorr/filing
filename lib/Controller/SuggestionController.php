<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Suggestions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

final class SuggestionController extends Controller {
	public function __construct(IRequest $request, private string $userId, private Suggestions $suggestions, private Classifier $classifier) {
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

	/** Runs locally. Nothing about the documents or the folders is sent to a provider. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/destinations')]
	public function destinations(array $files): JSONResponse {
		$asked = [];
		foreach (array_slice($files, 0, 25) as $file) {
			$file = is_array($file) ? $file : [];
			$id = is_scalar($file['id'] ?? null) ? (int)$file['id'] : 0;
			if ($id > 0 && is_string($file['name'] ?? null) && strlen($file['name']) <= 255) {
				$asked[$id] = ['name' => $file['name'], 'category' => is_string($file['category'] ?? null) ? $file['category'] : '',
					'folders' => Classifier::folders(is_array($file['folders'] ?? null) ? $file['folders'] : []),
					'sender' => $this->classifier->sender($this->userId, $id)];
			}
		}
		return $this->respond($this->suggestions->destinations($this->userId, $asked));
	}

	private function respond(array $data): JSONResponse {
		$response = new JSONResponse($data);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}
}
