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

	public static function rules(string $raw): array {
		$data = json_decode($raw, true);
		return isset($data['generation']) ? [$data] : ($data['rules'] ?? []);
	}

	public static function validWords(array $words): bool {
		if (!array_is_list($words) || count($words) < 1 || count($words) > 4) {
			return false;
		}
		foreach ($words as $word) {
			if (!is_string($word) || !preg_match('/^\pL[\pL\pN]{2,39}$/uD', $word)) {
				return false;
			}
		}
		return true;
	}

	public static function needsText(array $rules): bool {
		return in_array(true, array_column($rules, 'content'), true);
	}

	// Overlapping matches stay in the review queue, regardless of rule order.
	public static function select(array $rules, string $name, ?string $text = null): ?array {
		if (!preg_match('/\.(pdf|png|jpe?g)$/iD', $name)) {
			return null;
		}
		$tokens = preg_split('/[^\pL\pN]+/u', mb_strtolower(pathinfo($name, PATHINFO_FILENAME)), -1, PREG_SPLIT_NO_EMPTY);
		$content = [];
		if (self::needsText($rules)) {
			if (!$text || !preg_match('/\pL/u', $text)) {
				return null;
			}
			$content = preg_split('/[^\pL\pN]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
		}
		$selected = null;
		foreach ($rules as $rule) {
			$words = $rule['words'] ?? [];
			$matches = $words ? self::validWords($words) && !array_diff($words, !empty($rule['content']) ? $content : $tokens)
				: self::matches($rule['prefix'] ?? '', $name);
			if ($matches) {
				if ($selected !== null) {
					return null;
				}
				$selected = $rule;
			}
		}
		return $selected;
	}
}
