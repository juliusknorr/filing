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

require_once __DIR__ . '/../lib/Service/Naming.php';

$invoice = "Rechnungsnummer: NE-4589\n23.12.2026";
foreach ([
	['', $invoice, 'scan.PDF'],
	['{date} - Nordlicht - {number}', $invoice, '2026-12-23 - Nordlicht - NE-4589.PDF'],
	['{date}', $invoice . ' 2026-12-23', '2026-12-23.PDF'],
	['{date}', $invoice . ' 2027-01-03', null],
	['{date}', '31.02.2026', null],
	['{date}', 'Invoice number: 123', null],
	['{number}', 'Invoice No. 123', '123.PDF'],
	['{number}', $invoice . ' Invoice #999', null],
	['{number}', 'Invoice number: ../123', null],
	['../{date}', $invoice, null],
	['{sender}', $invoice, null],
	['{number}{number}{number}{number}{number}{number}{number}', 'Invoice #1234567890123456789012345678901234567890', null],
] as [$pattern, $text, $expected]) {
	if (\OCA\Filing\Service\Naming::render($pattern, $text, 'scan.PDF') !== $expected) {
		throw new RuntimeException('Unexpected name for ' . $pattern . ' on ' . $text);
	}
}

foreach ([
	['', '', []],
	['year', $invoice, ['2026']],
	['month', '2.3.2025', ['2025', '03']],
	['month', 'undated', null],
	['year', '2025-01-01 2026-01-01', null],
	['../other', $invoice, null],
] as [$grouping, $text, $expected]) {
	if (\OCA\Filing\Service\Naming::folders($grouping, $text) !== $expected) {
		throw new RuntimeException('Unexpected destination for ' . $grouping);
	}
}
