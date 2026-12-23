<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Filing\Controller;

use OCA\Filing\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;

/**
 * Routes are declared as PHP attributes on the methods, which is the current idiom;
 * appinfo/routes.php still works and is what older apps use.
 *
 * Access is deny-by-default: without #[NoAdminRequired] a route is admin-only, and
 * every route requires a logged-in user unless it carries #[PublicPage].
 */
class PageController extends Controller {
	public function __construct(
		IRequest $request,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * The app's page. #[NoCSRFRequired] is needed because the browser navigates here
	 * directly, without a token; never put it on a state-changing route.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		return new TemplateResponse(Application::APP_ID, 'index');
	}

}
