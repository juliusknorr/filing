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

// Shared with tests/rules.test.mjs, so the editor preview cannot drift from the server.
foreach (json_decode(file_get_contents(__DIR__ . '/rule-cases.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
	$rule = ['match' => $case['match'], 'conditions' => array_map(fn ($c) => array_combine(['field', 'op', 'value'], $c), $case['conditions'])];
	$state = Rule::select([$rule], $case['name'], $case['text']) ? true
		: ($case['text'] === '' && Rule::needsText([$rule], $case['name']) ? null : false);
	if ($state !== $case['expected']) {
		throw new RuntimeException('Unexpected result: ' . $case['title']);
	}
}

$name = fn (string $value, array $more = []) => $more + ['conditions' => [['field' => 'name', 'op' => 'contains', 'value' => $value]]];
$text = fn (string $value, string $op, array $more = []) => $more + ['conditions' => [
	['field' => 'name', 'op' => 'contains', 'value' => 'telekom'], ['field' => 'text', 'op' => $op, 'value' => $value]]];
$old = ['tags' => [], 'grouping' => '', 'pattern' => '', 'content' => false, 'prefix' => 'Telekom', 'words' => [], 'target' => 4, 'generation' => 'old'];
$low = $name('telekom', ['priority' => 4]);
$high = $name('telekom', ['priority' => 6]);
foreach ([
	'highest priority wins' => [[$low, $old, $high], null, $high, false],
	'old rules have priority 5' => [[$low, $old], null, $old, false],
	'ties at the top stay in Review' => [[$old, $name('telekom', ['priority' => 5]), $low], null, null, false],
	'a tie below the top is irrelevant' => [[$old, $name('telekom'), $high], null, $high, false],
	'disabled rules never match' => [[['enabled' => false] + $high, $old], null, $old, false],
	'disabled rules never cause ties' => [[['enabled' => false] + $old, $name('telekom')], null, $name('telekom'), false],
	'disabled rules never need text' => [[$text('mahnung', 'contains', ['enabled' => false, 'priority' => 9]), $old], null, $old, false],
	'enabled rules match' => [[['enabled' => true] + $old], null, ['enabled' => true] + $old, false],
	'undecided higher priority blocks' => [[$text('mahnung', 'contains', ['priority' => 6]), $old], null, null, true],
	'undecided equal priority blocks' => [[$text('mahnung', 'contains'), $old], null, null, true],
	'undecided lower priority is ignored' => [[$text('mahnung', 'contains', ['priority' => 4]), $old], null, $old, false],
	'excluded higher priority falls through' => [[$text('mahnung', 'excludes', ['priority' => 6]), $old], 'Mahnung', $old, true],
	'text without letters is missing' => [[$text('mahnung', 'excludes', ['priority' => 6]), $old], '123', null, true],
	'date folders need text' => [[$text('mahnung', 'contains', ['match' => 'any', 'grouping' => 'year'])], null,
		$text('mahnung', 'contains', ['match' => 'any', 'grouping' => 'year']), true],
] as $title => [$set, $content, $expected, $needs]) {
	foreach ([$set, array_reverse($set)] as $ordered) {
		if (Rule::select($ordered, 'Telekom_May.pdf', $content) != $expected || Rule::needsText($ordered, 'Telekom_May.pdf') !== $needs) {
			throw new RuntimeException('Unexpected decision: ' . $title);
		}
	}
}

$condition = ['field' => 'text', 'op' => 'contains', 'value' => " Telekom\tinternet telekom "];
$valid = Rule::validate([$condition, ['field' => 'name', 'op' => 'excludes', 'value' => 'copy']], 'any', 9);
if ($valid !== ['conditions' => [['field' => 'text', 'op' => 'contains', 'value' => 'internet telekom'], ['field' => 'name', 'op' => 'excludes', 'value' => 'copy']], 'match' => 'all', 'priority' => 9]) {
	throw new RuntimeException('Rule was not normalized');
}
foreach ([
	'no conditions' => [[], 'all', 5],
	'not a list' => [['a' => $condition], 'all', 5],
	'not an array' => ['text', 'all', 5],
	'scalar condition' => [['text'], 'all', 5],
	'too many conditions' => [array_fill(0, 11, $condition), 'all', 5],
	'only exclusions' => [[['op' => 'excludes'] + $condition], 'all', 5],
	'unknown field' => [[['field' => 'path'] + $condition], 'all', 5],
	'unknown operator' => [[['op' => 'regex'] + $condition], 'all', 5],
	'prefix on text' => [[['op' => 'starts', 'value' => 'Telekom'] + $condition], 'all', 5],
	'short prefix' => [[['field' => 'name', 'op' => 'starts', 'value' => 'ab']], 'all', 5],
	'long prefix' => [[['field' => 'name', 'op' => 'starts', 'value' => str_repeat('a', 81)]], 'all', 5],
	'value type' => [[['value' => ['telekom']] + $condition], 'all', 5],
	'missing value' => [[['field' => 'text', 'op' => 'contains']], 'all', 5],
	'too many words' => [[['value' => 'aaa bbb ccc ddd eee'] + $condition], 'all', 5],
	'long word' => [[['value' => str_repeat('a', 41)] + $condition], 'all', 5],
	'expression' => [[['value' => '.*'] + $condition], 'all', 5],
	'unknown match' => [[$condition], 'none', 5],
	'match type' => [[$condition], true, 5],
	'priority too low' => [[$condition], 'all', 0],
	'priority too high' => [[$condition], 'all', 10],
	'priority type' => [[$condition], 'all', '5'],
] as $title => $input) {
	if (Rule::validate(...$input) !== null) {
		throw new RuntimeException('Invalid rule accepted: ' . $title);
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

require __DIR__ . '/support/rule-flow.php';
