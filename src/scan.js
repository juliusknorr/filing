// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

import { preview } from './preview.js'

export function folderPath(input) {
	const parts = input.split('/').filter(Boolean)
	if (parts.some(part => part === '.' || part === '..' || part.includes('\\'))) {
		throw new Error('Invalid folder')
	}
	return '/' + parts.join('/')
}

// Each request is depth one. Yield between folders so the UI can stop or pause.
export async function* scan(input, recursive, list) {
	const root = folderPath(input)
	const pending = [root]
	while (pending.length) {
		const path = pending.pop()
		let entries
		try {
			entries = await list(path)
		} catch (error) {
			if (path === root) throw error
			yield { skipped: true, rows: [] }
			continue
		}
		const relative = path.slice(root.length).replace(/^\//, '')
		const prefix = relative ? relative + '/' : ''
		const folders = entries.filter(entry => entry.type === 'directory' && entry.basename && !entry.basename.startsWith('.') && !/[\/]/.test(entry.basename))
			.map(entry => (path === '/' ? '' : path) + '/' + entry.basename)
		yield { folders, skipped: false, rows: preview(entries).map(row => ({ ...row, current: prefix + row.basename })) }
		if (!recursive) return
		for (const child of folders) pending.push(child)
	}
}
