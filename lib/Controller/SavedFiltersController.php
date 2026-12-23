<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\Service\SavedFilters;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\Lock\LockedException;

final class SavedFiltersController extends Controller {
	public function __construct(IRequest $request, private string $userId, private SavedFilters $saved) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/filters')]
	public function index(): JSONResponse {
		return new JSONResponse($this->saved->list($this->userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/filters')]
	public function change(string $action = '', string $id = '', string $name = '',
		string $search = '', array $filters = [], bool $oldest = false): JSONResponse {
		try {
			$list = $this->saved->change($this->userId, $action, $id, $name, $search, $filters, $oldest);
		} catch (LockedException) {
			// Another tab is saving right now.
			$list = null;
		}
		return new JSONResponse($list ?? [], $list === null ? 409 : 200);
	}
}
