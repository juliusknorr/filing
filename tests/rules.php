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

$legacy = ['prefix' => 'DemoNet_', 'generation' => 'one', 'target' => 4];
$words = ['prefix' => '', 'words' => ['internet', 'telekom'], 'generation' => 'two', 'target' => 5];
$rules = Rule::rules(json_encode(['rules' => [$legacy, $words]], JSON_THROW_ON_ERROR));
if (Rule::rules(json_encode($legacy, JSON_THROW_ON_ERROR)) !== [$legacy]) {
	throw new RuntimeException('Legacy rule was lost');
}
foreach ([
	['Internet-2027-TELEKOM.pdf', $words],
	['DemoNet_January.pdf', $legacy],
	['Internet_TelekomXYZ.pdf', null],
	['Telekom.pdf', null],
	['DemoNet_Internet_Telekom.pdf', null],
	['Telekom_Internet.exe', null],
] as [$name, $expected]) {
	if (Rule::select($rules, $name) !== $expected || Rule::select(array_reverse($rules), $name) !== $expected) {
		throw new RuntimeException('Unexpected routing for ' . $name);
	}
}
foreach ([[], ['.*'], ['../Home'], ['abc', 'def', 'ghi', 'jkl', 'mno'], [42]] as $invalid) {
	if (Rule::validWords($invalid)) {
		throw new RuntimeException('Invalid word list accepted');
	}
}

$content = ['content' => true, 'words' => ['müller', 'versicherung'], 'target' => 6];
foreach ([
	['scan.pdf', "Versicherung\nMÜLLER.", $content],
	['Müller_Versicherung.png', 'Other sender', null],
	['scan.jpg', 'Müller Versicherungen', null],
	['DemoNet_1.pdf', 'Müller Versicherung', null],
	['DemoNet_1.pdf', null, null],
	['DemoNet_1.pdf', 'Other sender', $legacy],
] as [$name, $text, $expected]) {
	if (Rule::select([...$rules, $content], $name, $text) !== $expected) {
		throw new RuntimeException('Unexpected content decision for ' . $name);
	}
}
