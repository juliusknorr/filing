<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\Service\Classifier;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

final class ClassificationController extends Controller {
	public function __construct(IRequest $request, private string $userId, private Classifier $classifier) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/classification')]
	public function toggle(int $id, bool $enabled): JSONResponse {
		if ($enabled) {
			return new JSONResponse([], $this->classifier->enable($this->userId, $id) ? 200 : 409);
		}
		$this->classifier->disable($this->userId, $id);
		return new JSONResponse([]);
	}

	/** Files that were in the folder before it opted in, after the user confirmed their number. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/classification/queue')]
	public function queue(int $id, array $files): JSONResponse {
		$files = self::ids($files);
		$added = $files ? $this->classifier->queue($this->userId, $id, $files) : null;
		return $added === null ? new JSONResponse([], 409) : new JSONResponse(['added' => $added]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/proposals')]
	public function proposals(array $files): JSONResponse {
		$response = new JSONResponse($this->classifier->proposals($this->userId, self::ids($files)));
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	private static function ids(array $files): array {
		return array_values(array_unique(array_filter(array_map(fn ($id) => is_scalar($id) ? (int)$id : 0, array_slice($files, 0, 500)), fn (int $id) => $id > 0)));
	}
}
