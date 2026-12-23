<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\BackgroundJob\IndexLibrary;
use OCA\Filing\Service\Library;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;

final class LibraryController extends Controller {
	public function __construct(IRequest $request, private string $userId, private Library $library, private IJobList $jobs) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/library')]
	public function index(string $action = 'list', int $id = 0, array $changes = [], string $revision = '',
		string $search = '', array $filters = [], bool $oldest = false, int $offset = 0): JSONResponse {
		if (!in_array($action, ['list', 'add', 'remove', 'recursive', 'direct', 'pause', 'resume', 'step', 'rescan', 'edit', 'detail', 'options'], true)) {
			return new JSONResponse([], 400);
		}
		$data = $this->library->run($this->userId, $action, $id, $changes, $revision,
			['search' => $search] + $filters, $oldest, $offset);
		if ($action === 'add' && empty($data['error'])) {
			$this->jobs->add(IndexLibrary::class, [$this->userId]);
		} elseif ($action === 'remove' && !(array)$data['roots']) {
			$this->jobs->remove(IndexLibrary::class, [$this->userId]);
		}
		$response = new JSONResponse($data, isset($data['error']) ? 409 : 200);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}
}
