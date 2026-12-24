<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

final class Naming {
	public static function folders(string $grouping, string $text): ?array {
		if ($grouping === '') {
			return [];
		}
		$date = self::fields($text)['date'];
		if (!$date || !in_array($grouping, ['year', 'month'], true)) {
			return null;
		}
		return array_slice(explode('-', $date), 0, $grouping === 'year' ? 1 : 2);
	}

	public static function fields(string $text): array {
		$dates = [];
		preg_match_all('/\b(?:(\d{4})-(\d{2})-(\d{2})|(\d{1,2})\.(\d{1,2})\.(\d{4}))\b/u', $text, $matches, PREG_SET_ORDER);
		foreach ($matches as $match) {
			[$year, $month, $day] = $match[1] !== '' ? array_slice($match, 1, 3) : [$match[6], $match[5], $match[4]];
			if (!checkdate((int)$month, (int)$day, (int)$year)) {
				$dates = [];
				break;
			}
			$dates[sprintf('%04d-%02d-%02d', $year, $month, $day)] = true;
		}
		preg_match_all('/\b(?:invoice\h*(?:number|no\.?|#)|rechnungs-?(?:nummer|nr\.?))\h*:?\h*([a-z0-9][a-z0-9-]{1,39})(?=\h|\R|$)/iu', $text, $matches);
		$numbers = array_unique($matches[1]);
		return [
			'date' => count($dates) === 1 ? array_key_first($dates) : null,
			'number' => count($numbers) === 1 && preg_match('/[0-9]/', $numbers[0]) ? $numbers[0] : null,
		];
	}

	/** The first line with a letter. Letters and invoices usually start with who sent them. */
	public static function sender(string $text): string {
		preg_match('/^\h*([^\r\n]*\pL[^\r\n]*)/mu', $text, $sender);
		return mb_substr(trim($sender[1] ?? ''), 0, 80);
	}

	public static function valid(string $pattern): bool {
		return strlen($pattern) <= 150 && trim($pattern) === $pattern
			&& preg_match('/^(?:[\pL\pN _-]|\{date\}|\{number\})+$/uD', $pattern)
			&& str_contains($pattern, '{');
	}

	public static function render(string $pattern, string $text, string $original): ?string {
		if ($pattern === '') {
			return $original;
		}
		if (!self::valid($pattern)) {
			return null;
		}
		foreach (self::fields($text) as $key => $value) {
			if ($value !== null) {
				$pattern = str_replace('{' . $key . '}', $value, $pattern);
			}
		}
		$name = $pattern . '.' . pathinfo($original, PATHINFO_EXTENSION);
		return str_contains($name, '{') || strlen($name) > 255 ? null : $name;
	}
}
