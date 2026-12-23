<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

final class Rule {
	public const PRIORITY = 5;
	private const CONDITIONS = 10;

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

	// Rules saved by 0.13.1 and older keep a single condition in prefix, words and content.
	public static function conditions(array $rule): array {
		if (isset($rule['conditions'])) {
			return $rule['conditions'];
		}
		return [!empty($rule['words'])
			? ['field' => empty($rule['content']) ? 'name' : 'text', 'op' => 'contains', 'value' => implode(' ', $rule['words'])]
			: ['field' => 'name', 'op' => 'starts', 'value' => $rule['prefix'] ?? '']];
	}

	// Returns the normalized matching part of a rule or null when any of it is invalid.
	public static function validate(mixed $conditions, mixed $match, mixed $priority): ?array {
		if (!is_array($conditions) || !array_is_list($conditions) || count($conditions) > self::CONDITIONS
			|| !in_array($match, ['all', 'any'], true) || !is_int($priority) || $priority < 1 || $priority > 9) {
			return null;
		}
		$included = 0;
		foreach ($conditions as &$condition) {
			$field = $condition['field'] ?? null;
			$op = $condition['op'] ?? null;
			$value = $condition['value'] ?? null;
			if (!in_array($field, ['name', 'text'], true) || !is_string($value)) {
				return null;
			}
			if ($op === 'starts') {
				if ($field !== 'name' || !self::valid($value)) {
					return null;
				}
			} else {
				$words = preg_split('/\s+/u', mb_strtolower($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
				if (!in_array($op, ['contains', 'excludes'], true) || !self::validWords($words)) {
					return null;
				}
				$words = array_unique($words);
				sort($words);
				$value = implode(' ', $words);
			}
			$included += $op === 'excludes' ? 0 : 1;
			$condition = ['field' => $field, 'op' => $op, 'value' => $value];
		}
		// Exclusions alone would file every other document.
		return $included === 0 ? null : ['conditions' => $conditions, 'match' => $included === 1 ? 'all' : $match, 'priority' => $priority];
	}

	private static function tokens(string $text): array {
		return preg_split('/[^\pL\pN]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
	}

	// Null means undecided: the outcome depends on text that is not available.
	private static function evaluate(array $rule, string $name, array $tokens): ?bool {
		$valid = self::validate(self::conditions($rule), $rule['match'] ?? 'all', $rule['priority'] ?? self::PRIORITY);
		if ($valid === null) {
			return false;
		}
		$included = $required = [];
		foreach ($valid['conditions'] as ['field' => $field, 'op' => $op, 'value' => $value]) {
			$words = explode(' ', $value);
			$known = $tokens[$field] !== null;
			if ($op === 'excludes') {
				$required[] = $known ? !array_intersect($words, $tokens[$field]) : null;
			} elseif ($op === 'starts') {
				$included[] = self::matches($value, $name);
			} else {
				$included[] = $known ? !array_diff($words, $tokens[$field]) : null;
			}
		}
		$any = $valid['match'] === 'any';
		$required[] = in_array($any, $included, true) ? $any : (in_array(null, $included, true) ? null : !$any);
		return in_array(false, $required, true) ? false : (in_array(null, $required, true) ? null : true);
	}

	// Matching and undecided rules of the highest priority that has any, as [rule, state] pairs.
	private static function contenders(array $rules, string $name, ?string $text): array {
		if (!preg_match('/\.(pdf|png|jpe?g)$/iD', $name)) {
			return [];
		}
		$tokens = [
			'name' => self::tokens(pathinfo($name, PATHINFO_FILENAME)),
			'text' => $text && preg_match('/\pL/u', $text) ? self::tokens($text) : null,
		];
		$levels = [];
		foreach ($rules as $rule) {
			if (($rule['enabled'] ?? true) && ($state = self::evaluate($rule, $name, $tokens)) !== false) {
				$levels[$rule['priority'] ?? self::PRIORITY][] = [$rule, $state];
			}
		}
		return $levels ? $levels[max(array_keys($levels))] : [];
	}

	// Extract text only if it can change the outcome or the selected rule reads fields from it.
	public static function needsText(array $rules, string $name): bool {
		$top = self::contenders($rules, $name, null);
		return in_array(null, array_column($top, 1), true)
			|| (count($top) === 1 && (($top[0][0]['pattern'] ?? '') !== '' || ($top[0][0]['grouping'] ?? '') !== ''));
	}

	// The highest priority wins. Ties and undecided rules stay in the review queue, regardless of rule order.
	public static function select(array $rules, string $name, ?string $text = null): ?array {
		$top = self::contenders($rules, $name, $text);
		return count($top) === 1 && $top[0][1] ? $top[0][0] : null;
	}
}
