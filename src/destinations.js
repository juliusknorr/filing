// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

export function parent(row) {
	return '/' + row.current.slice(0, -row.basename.length - 1)
}

function terms(value) {
	const words = value.normalize('NFKC').toLowerCase().match(/\p{L}{3,}/gu) ?? []
	return new Set(words.filter(word => !['scan', 'document', 'pdf', 'png', 'jpg', 'jpeg', 'other'].includes(word)))
}

export function suggest(row, folders, rows) {
	const current = parent(row)
	const tokens = terms([row.basename, row.suggested, row.category].join(' '))
	const scores = new Map()
	for (const path of folders) {
		const matches = [...terms(path.split('/').pop())].filter(word => tokens.has(word))
		scores.set(path, { path, matches, score: matches.length * 3 })
	}
	for (const example of rows) {
		if (example.id === row.id) continue
		const entry = scores.get(parent(example))
		if (!entry) continue
		const matches = [...terms(example.basename)].filter(word => tokens.has(word))
		if (matches.length > (entry.example?.length ?? 0)) entry.example = matches
	}
	const ranked = [...scores.values()].map(item => ({
		...item, score: item.score + (item.example?.length ?? 0),
	})).sort((a, b) => b.score - a.score)
	const best = ranked[0]
	if (!best?.score || best.path === current || best.score === ranked[1]?.score) return null
	return { path: best.path, words: [...new Set([...best.matches, ...best.example ?? []])].join(', ') }
}

export function privateNode(stat, owner) {
	const props = stat.props
	return Boolean(owner && props?.['owner-id'] === owner
		&& props['share-types'] === '' && props['mount-type'] === ''
		&& String(props['is-mount-root']) === 'false')
}

export async function checkMove(client, root, source, target, metadata) {
	const owner = root.split('/')[2]
	const paths = new Set()
	for (const folder of [source, target]) {
		if (folder === '/') continue
		if (!folder.startsWith('/')) throw Error('Invalid folder')
		let path = ''
		for (const part of folder.slice(1).split('/')) {
			if (!part || part.startsWith('.') || part.includes('\\')) throw Error('Invalid folder')
			path += '/' + part
			paths.add(path)
		}
	}
	for (const path of paths) {
		const { data } = await client.stat(root.slice(0, -1) + path, metadata)
		if (data.type !== 'directory' || !privateNode(data, owner)) throw Error('Unsupported folder')
	}
}
