// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

/** Suggest conservative changes without inferring dates from file timestamps. */
export function preview(entries) {
	const occupied = new Set(entries.map(entry => entry.basename.toLowerCase()))
	const rows = []
	for (const { basename, type, props, etag } of entries) {
		if (type !== 'file' || basename.startsWith('.') || !/\.(pdf|png|jpe?g)$/i.test(basename)) continue
		const dot = basename.lastIndexOf('.')
		const stem = basename.slice(0, dot).replace(/[_\s]+/g, ' ').trim()
		const suggested = stem ? stem + basename.slice(dot) : basename
		const key = suggested.toLowerCase()
		const conflict = suggested !== basename && occupied.has(key)
		occupied.add(key)
		rows.push({ basename, suggested, conflict, etag, id: String(props?.fileid ?? "") })
	}
	return rows
}
