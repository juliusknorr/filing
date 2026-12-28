// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

export function parent(row) {
	return '/' + row.current.slice(0, -row.basename.length - 1)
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

export function folderPath(input) {
	const parts = input.split('/').filter(Boolean)
	if (parts.some(part => part === '.' || part === '..' || part.includes('\\'))) {
		throw new Error('Invalid folder')
	}
	return '/' + parts.join('/')
}
