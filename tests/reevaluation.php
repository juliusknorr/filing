<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Upgrades only evaluate documents again when a revision was raised. This fails when code that decides the results changes.
// Raise the revision if the results can differ, then update the hash.

use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Library;

require __DIR__ . '/../lib/Service/Classifier.php';
require __DIR__ . '/../lib/Service/Library.php';

function source(string $class, string ...$methods): string {
	$source = '';
	foreach ($methods as $name) {
		$method = new \ReflectionMethod($class, $name);
		$source .= implode('', array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
	}
	return $source;
}

$text = file_get_contents(__DIR__ . '/../lib/Service/Extractor.php') . file_get_contents(__DIR__ . '/../lib/Service/Naming.php');
foreach ([
	'Classifier' => [Classifier::REVISION, 2, $text . json_encode((new \ReflectionClass(Classifier::class))->getConstant('CATEGORIES')) . source(Classifier::class, 'prompt', 'parse'), '7205b10e55abf7fcc5d8f852c3cdec5c'],
	'Library' => [Library::REVISION, 2, $text . source(Library::class, 'extract'), '165da9d1bfea734515e58672a0cc5488'],
] as $class => [$revision, $expected, $source, $hash]) {
	if ($revision !== $expected || md5($source) !== $hash) {
		throw new \RuntimeException("The results of $class may have changed. Check $class::REVISION, then use " . md5($source));
	}
}
