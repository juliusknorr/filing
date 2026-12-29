<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\BackgroundJob\Backlog;
use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Suggestions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;

final class ClassificationController extends Controller {
	public function __construct(IRequest $request, private string $userId, private Classifier $classifier, private Suggestions $suggestions, private IJobList $jobs) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/classification')]
	public function toggle(int $id, bool $enabled): JSONResponse {
		if ($enabled) {
			if (!$this->classifier->enable($this->userId, $id)) {
				return new JSONResponse([], 409);
			}
			$this->jobs->add(Backlog::class, [$this->userId, $id]);
			return new JSONResponse([]);
		}
		$this->classifier->disable($this->userId, $id);
		return new JSONResponse([]);
	}

	/** The instructions for one document that the browser sends to the provider. Nothing is sent here. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/classification/prompt')]
	public function prompt(int $id, string $text, bool $name = false): JSONResponse {
		$text = mb_strcut($text, 0, 1048576);
		$response = new JSONResponse(['prompt' => Classifier::prompt($text, $this->suggestions->known($this->userId, $id, $text), $name ? 'filename' : 'document')]);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}
}
