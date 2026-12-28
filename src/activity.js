// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

export function historyRow(entry) {
	return {
		id: String(entry.file_id), current: entry.target_path, etag: entry.revision,
		basename: entry.target_path.split('/').pop(),
	}
}

export function latestByFile(entries) {
	const latest = new Map()
	for (const entry of entries) {
		const id = String(entry.file_id)
		if (!latest.has(id)) latest.set(id, entry)
	}
	return latest
}

export function mergeRows(oldRows, incoming) {
	const previous = new Map(oldRows.map(row => [row.id, row]))
	return incoming.map(row => {
		const old = previous.get(row.id)
		if (!old) return row
		if (old.etag === row.etag && old.current === row.current) return old
		if (!old.problem) return row
		// Filing failed because the document changed. The reason stays, and so does what the user entered.
		return { ...row, problem: old.problem, destination: old.destination, ...(old.touched && { suggested: old.suggested, touched: true }) }
	})
}
