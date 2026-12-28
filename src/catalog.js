// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

/** Fields of two documents in the order of the first one. A missing value equals an empty one. */
export function differences(left, right) {
	return Object.keys(left).map(key => {
		const values = [left[key], right[key]].map(value => String(value ?? ''))
		return { key, values, different: values[0] !== values[1] }
	})
}
