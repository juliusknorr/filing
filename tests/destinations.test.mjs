// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { folderPath, parent } from '../src/destinations.js'
import { rename } from '../src/filing.js'

const row = { current: 'Scans/scan.pdf', basename: 'scan.pdf', suggested: 'Telekom.pdf', etag: 'a', id: '2' }
const props = { 'owner-id': 'demo', 'share-types': '', 'mount-type': '', 'is-mount-root': 'false' }

function clientWith(overrides = {}) {
	const moves = []
	return {
		moves,
		async stat(path) {
			const directory = !path.endsWith('.pdf')
			return { data: { type: directory ? 'directory' : 'file', etag: 'a', props: { ...props, fileid: 2, ...overrides[path] } } }
		},
		async moveFile(from, to, options) {
			assert.equal(options.overwrite, false)
			assert.equal(options.headers['If-Match'], '"a"')
			moves.push([from, to])
		},
	}
}

test('move and rename together then restore the original location', async () => {
	const client = clientWith()
	const moved = await rename(client, '/files/demo/', row, 'Bill.pdf', '/')
	assert.equal(parent(moved), '/')
	const restored = await rename(client, '/files/demo/', moved, row.basename, parent(row))
	assert.equal(restored.current, row.current)
	assert.deepEqual(client.moves, [
		['/files/demo/Scans/scan.pdf', '/files/demo/Bill.pdf'],
		['/files/demo/Bill.pdf', '/files/demo/Scans/scan.pdf'],
	])
})

test('reject shared ancestors, mounted targets, unknown owners and traversal before MOVE', async () => {
	for (const overrides of [
		{ '/files/demo/Scans': { 'share-types': [0] } },
		{ '/files/demo/Home': { 'mount-type': 'external' } },
		{ '/files/demo/Home/Bills': { 'is-mount-root': 'true' } },
		{ '/files/demo/Scans/scan.pdf': { 'owner-id': undefined } },
	]) {
		const client = clientWith(overrides)
		await assert.rejects(rename(client, '/files/demo/', row, row.basename, '/Home/Bills'))
		assert.equal(client.moves.length, 0)
	}
	await assert.rejects(rename(clientWith(), '/files/demo/', row, row.basename, '/Home/../Bills'))
})

test('folder paths from links cannot leave the home folder', () => {
	assert.equal(folderPath('Work//Scans/'), '/Work/Scans')
	assert.throws(() => folderPath('/Work/../Other'))
})
