<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Runs the real service. Only the used parts of the public API are replaced.

namespace OCP\Config;
class IUserConfig {
	public array $stored = [];
	private array $cache = [];
	public function clearCache($uid) { unset($this->cache[$uid]); }
	public function getValueArray($uid, $app, $key, $default, $lazy) { return $this->cache[$uid] ??= $this->stored[$uid] ?? $default; }
	public function setValueArray($uid, $app, $key, $value, $lazy) { $this->cache[$uid] = $this->stored[$uid] = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true); }
}

namespace OCP\Lock;
class ILockingProvider {
	public const LOCK_EXCLUSIVE = 1;
	public array $held = [];
	public function acquireLock($key) { if (strlen($key) > 64) { throw new \RuntimeException('Lock key too long'); } if (isset($this->held[$key])) { throw new \RuntimeException('Locked'); } $this->held[$key] = true; }
	public function releaseLock($key) { unset($this->held[$key]); }
}

namespace Test;

use OCA\Filing\Service\SavedFilters;

require_once __DIR__ . '/../lib/Service/SavedFilters.php';

function same(mixed $actual, mixed $expected, string $message): void {
	if ($actual !== $expected) {
		throw new \RuntimeException($message . ': ' . json_encode($actual) . ' instead of ' . json_encode($expected));
	}
}

$config = new \OCP\Config\IUserConfig();
$locks = new \OCP\Lock\ILockingProvider();
$filters = new SavedFilters($config, $locks);
$add = fn (string $name, string $search = 'x', array $values = [], bool $oldest = false) => $filters->change('alice', 'add', '', $name, $search, $values, $oldest);
$names = fn (string $uid = 'alice') => array_column($filters->list($uid), 'name');

$values = ['sender' => 'Größe', 'kind' => 'Invoice', 'date' => '2026-12', 'tags' => 'Tax', 'folder' => '/Bills'];
$saved = $add("  Tax \t 2026 ", 'Über', $values, true)[0];
same($saved, ['id' => $saved['id'], 'name' => 'Tax 2026', 'search' => 'Über', 'filters' => $values, 'oldest' => true], 'Saved values');
same((bool)preg_match('/^[0-9a-f]{16}$/D', $saved['id']), true, 'Identifier');

foreach ([
	'Empty name' => [''], 'Blank name' => [" \u{a0}\n"], 'Long name' => [str_repeat('ü', 65)], 'Control character' => ["a\x07b"], 'Broken name' => ["\xff"],
	'Same name' => ['tax 2026'], 'Nothing set' => ['New', ''], 'Unknown key' => ['New', '', ['path' => 'x']], 'List' => ['New', '', ['x']],
	'Nested value' => ['New', '', ['sender' => ['x']]], 'Number' => ['New', '', ['sender' => 1]], 'Empty value' => ['New', 'x', ['sender' => '']],
	'Long value' => ['New', '', ['sender' => str_repeat('a', 161)]], 'Long search' => ['New', str_repeat('a', 1001)], 'Broken value' => ['New', "\xff"],
] as $case => $arguments) {
	same($add(...$arguments), null, $case);
}
same([$names(), $locks->held], [['Tax 2026'], []], 'Rejected filters change nothing and release the lock');
same([count($add('Sorted', '', [], true)), count($add(str_repeat('ü', 64)))], [2, 3], 'Sort order alone and longest name');

// Rename keeps the identifier, so links stay valid. A new capitalization of the same name is allowed.
same($filters->change('alice', 'rename', $saved['id'], 'TAX 2026')[0], array_replace($saved, ['name' => 'TAX 2026']), 'Rename');
same([$filters->change('alice', 'rename', $saved['id'], 'sorted'), $filters->change('alice', 'rename', 'missing', 'Other'),
	$filters->change('alice', 'rename', $saved['id'], ''), $filters->change('alice', 'other', $saved['id'], 'Other')], [null, null, null, null], 'Rejected changes');

// Other accounts neither see nor change the filters.
same([$names('bob'), $filters->change('bob', 'delete', $saved['id']), $filters->change('bob', 'rename', $saved['id'], 'Mine')], [[], [], null], 'Other account');
$filters->change('bob', 'add', '', 'TAX 2026', 'x');
same([$names('bob'), count($names())], [['TAX 2026'], 3], 'Same name in another account');

// A second tab with an outdated cache keeps what the first one saved.
$other = clone $config;
$tab = new SavedFilters($other, $locks);
$tab->list('alice');
$add('First tab');
$other->stored = $config->stored;
same(array_slice(array_column($tab->change('alice', 'add', '', 'Second tab', 'x'), 'name'), -2), ['First tab', 'Second tab'], 'Concurrent tabs');
$locks->held['filing/' . md5('filters/alice')] = true;
try {
	$add('While locked');
	throw new \LogicException('Changed without the lock');
} catch (\RuntimeException) {
}
$locks->held = [];

$filters->change('alice', 'delete', $saved['id']);
same([in_array('TAX 2026', $names(), true), count($names())], [false, 3], 'Deleted');
same(count($filters->change('alice', 'delete', $saved['id'])), 3, 'Deleted twice');
for ($i = 3; $i < 30; $i++) {
	$add('Filter ' . $i);
}
same([count($names()), $add('One too many')], [30, null], 'Limit');
