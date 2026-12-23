<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

final class Rule {
	public static function valid(string $prefix): bool {
		return preg_match('/^[\pL\pN][\pL\pN _.-]{2,79}$/uD', $prefix) === 1;
	}

	public static function matches(string $prefix, string $name): bool {
		return self::valid($prefix) && str_starts_with($name, $prefix)
			&& preg_match('/\.(pdf|png|jpe?g)$/iD', $name) === 1;
	}
}
