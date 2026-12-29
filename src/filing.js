// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

import { parent, checkMove, privateNode } from './destinations.js'

export const ocr = 'core:image2text:ocr'
export const text = 'core:text2text'
const categories = ['invoice', 'receipt', 'contract', 'insurance', 'letter', 'other']

export function validName(original, name) {
	return typeof name === 'string' && !/^[. ]|[\\/:*?"<>|\x00-\x1f]/.test(name)
		&& name.endsWith(original.slice(original.lastIndexOf('.')))
		&& new TextEncoder().encode(name).length <= 255
}

export function sameRevision(row, stat) {
	return Boolean(row.etag && row.id && row.etag === stat.etag && row.id === String(stat.props?.fileid))
}

export const metadata = {
	details: true,
	headers: { 'Content-Type': 'application/xml' },
	data: '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><d:getetag/><d:resourcetype/><oc:fileid/></d:prop></d:propfind>',
}

const moveMetadata = {
	...metadata,
	data: metadata.data.replace('<d:propfind ', '<d:propfind xmlns:nc="http://nextcloud.org/ns" ')
		.replace('</d:prop>', '<oc:owner-id/><oc:share-types/><nc:mount-type/><nc:is-mount-root/></d:prop>'),
}

/** With "create" the last folder of the destination does not exist yet. It is added once everything else is checked. */
export async function rename(client, root, row, name, destination = parent(row), prepare = async () => {}, create = false) {
	const moving = destination !== parent(row)
	if (!validName(row.basename, name) || (!moving && name === row.basename)) throw Error('Invalid name')
	const source = root + row.current
	const current = (destination === '/' ? '' : destination.slice(1) + '/') + name
	const target = root + current
	if (moving) await checkMove(client, root, parent(row), create ? destination.slice(0, destination.lastIndexOf('/')) || '/' : destination, moveMetadata)
	const { data: before } = await client.stat(source, moving ? moveMetadata : metadata)
	if (!sameRevision(row, before)) throw Error('Stale file')
	if (moving && !privateNode(before, root.split('/')[2])) throw Error('Unsupported folder')
	if (create) {
		await client.createDirectory(root + destination.slice(1)).catch(error => {
			// Somebody was faster. It is checked like any other folder.
			if (error.status !== 405) throw error
		})
		await checkMove(client, root, parent(row), destination, moveMetadata)
	}
	await prepare(current)
	await client.moveFile(source, target, { overwrite: false, headers: { 'If-Match': '"' + row.etag + '"' } })
	const { data } = await client.stat(target, metadata)
	if (String(data.props?.fileid) !== row.id || !data.etag) throw Error('Verify destination')
	return { ...row, current, basename: name, suggested: name, etag: data.etag, conflict: false }
}

/** The server adds the instructions and the folders that may fit. */
export async function classify(row, run, useOcr, instruct) {
	const input = useOcr ? (await run(ocr, [Number(row.id)]))?.[0] : row.basename
	if (typeof input !== 'string' || !input.trim()) throw Error('No text')
	const result = await run(text, await instruct(input))
	const { category, title, folders } = JSON.parse(result.trim().replace(/^```(?:json)?\s*\n([^]*)\n```$/, '$1'))
	if (!categories.includes(category) || typeof title !== 'string' || !title.trim()) throw Error('Invalid result')
	const suggested = title.trim() + row.basename.slice(row.basename.lastIndexOf('.'))
	if (!validName(row.basename, suggested)) throw Error('Invalid title')
	return { category, suggested, folders: Array.isArray(folders) ? folders.filter(path => typeof path === 'string') : [] }
}

/** Puts suggestions from the background into rows, unless the file changed, the user already worked on it or it is held right now. */
export function applyProposals(rows, proposals, held = () => false) {
	const known = new Map(proposals.map(proposal => [proposal.id, proposal]))
	for (const row of rows) {
		const proposal = known.get(row.id)
		if (held(row)) continue
		row.waiting = !proposal?.title && ['queued', 'running'].includes(proposal?.state)
		// While a file is evaluated again, its earlier suggestion still counts.
		if (!proposal?.title || proposal.revision !== row.etag || row.category) continue
		// A name from the user stays, the folders still help.
		row.folders = proposal.folders
		if (row.touched) continue
		const suggested = proposal.title + row.basename.slice(row.basename.lastIndexOf('.'))
		if (categories.includes(proposal.category) && validName(row.basename, suggested)) {
			Object.assign(row, { suggested, category: proposal.category, conflict: false, ai: true })
		}
	}
}

/** Nextcloud keeps tasks with their input and output for months, so they are deleted once the result is here. */
export async function runTask(request, type, input, wait) {
	let { task } = await request('schedule', { appId: 'filing', type, input: { input } })
	const path = 'task/' + task.id
	try {
		for (let tries = 0; tries < 90; tries++) {
			if (task.status === 'STATUS_SUCCESSFUL') return task.output.output
			if (!['STATUS_SCHEDULED', 'STATUS_RUNNING'].includes(task.status)) break
			await wait()
			task = (await request(path)).task
		}
		throw Error('Task incomplete')
	} finally {
		await request(path, undefined, 'DELETE').catch(() => {})
	}
}
