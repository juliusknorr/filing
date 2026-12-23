<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

use OCA\Filing\Service\Library;

require_once __DIR__ . '/../lib/Service/Library.php';

foreach ([
	[['/Bills'], '/Bills/a.pdf', false, true],
	[['/Bills'], '/Bills/2026/a.pdf', false, false],
	[['/Bills'], '/Bills/2026/a.pdf', true, true],
	[['/Bills', '/Bills/2026'], '/Bills/2026/a.pdf', false, true],
	[['/Bills'], '/Bills2/a.pdf', true, false],
	[[null], '/Bills/a.pdf', true, false],
	[['/'], '/.trash/a.pdf', true, false],
	[['/'], '/a.pdf', false, true],
	[[], '/a.pdf', true, false],
] as [$roots, $path, $recursive, $expected]) {
	if (Library::contains($roots, $path, $recursive) !== $expected) {
		throw new RuntimeException('Scope mismatch for ' . $path);
	}
}
if (!Library::validChanges(['sender' => 'Acme']) || Library::validChanges(['path' => '/test'])
	|| Library::validChanges(['sender' => []]) || Library::validChanges(['amount' => str_repeat('a', 161)])) {
	throw new RuntimeException('Invalid metadata validation');
}
