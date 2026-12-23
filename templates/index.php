<?php
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Templates render inside Nextcloud's page frame. Escape everything you print with
 * p(); inline <script> is blocked by the Content Security Policy, so behaviour goes
 * into a file loaded with Util::addScript().
 *
 * The asset name is "<appid>-main": Util::addScript() resolves js/<name>.mjs first
 * (the Vite build output) and falls back to js/<name>.js (the plain script), and
 * Util::addStyle() loads css/<name>.css. The same template serves both stages.
 */

use OCA\Filing\AppInfo\Application;

\OCP\Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
\OCP\Util::addStyle(Application::APP_ID, Application::APP_ID . '-main');
?>

<!-- #app-content is the server's hook for the main panel background and scrolling. -->
<div id="app-content"><div id="filing"></div></div>
