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

export function isFiled(row, latest) {
	const entry = latest.get(row.id)
	return Boolean(entry && !Number(entry.reverses) && entry.target_path === row.current && entry.revision === row.etag)
}

export function mergeRows(oldRows, incoming) {
	const previous = new Map(oldRows.map(row => [row.id, row]))
	return incoming.map(row => {
		const old = previous.get(row.id)
		return old && old.etag === row.etag && old.current === row.current ? old : row
	})
}
