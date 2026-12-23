<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

use OCA\Filing\Service\Rule;

require_once __DIR__ . '/../lib/Service/Rule.php';

foreach ([
	['DemoNet_', 'DemoNet_January.pdf', true],
	['Müller', 'Müller Rechnung.JPG', true],
	['DemoNet_', 'Old_DemoNet_January.pdf', false],
	['DemoNet_', 'demonet_january.pdf', false],
	['DemoNet_', 'DemoNet_January.pdf.exe', false],
	['', 'any.pdf', false],
	['..', '...pdf', false],
	['a/b', 'a/b.pdf', false],
] as [$prefix, $name, $expected]) {
	if (Rule::matches($prefix, $name) !== $expected) {
		throw new RuntimeException('Unexpected filing decision for ' . $name);
	}
}
