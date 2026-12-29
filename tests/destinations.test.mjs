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

test('a new folder is created after all checks and only below a private folder', async () => {
	const missing = { exists: false }
	const setup = (overrides = {}) => {
		const client = clientWith(overrides)
		const { stat } = client
		const calls = []
		return Object.assign(client, {
			calls,
			async stat(path) {
				if (path === '/files/demo/Home/Power' && !missing.exists) throw Error('404')
				return stat(path)
			},
			async createDirectory(path) {
				calls.push(path)
				missing.exists = true
			},
		})
	}
	const client = setup()
	const create = (client, name = 'Bill.pdf') => rename(client, '/files/demo/', row, name, '/Home/Power', async () => client.calls.push('prepare'), true)
	assert.equal((await create(client)).current, 'Home/Power/Bill.pdf')
	assert.deepEqual([client.calls, client.moves.length], [['/files/demo/Home/Power', 'prepare'], 1])
	for (const overrides of [{ '/files/demo/Home': { 'share-types': [0] } }, { '/files/demo/Scans/scan.pdf': { fileid: 3 } }]) {
		missing.exists = false
		const client = setup(overrides)
		await assert.rejects(create(client))
		assert.deepEqual([client.calls, client.moves], [[], []])
	}
	// It exists by now. Other failures stop before the move.
	missing.exists = true
	const late = Object.assign(setup(), { createDirectory: async () => { throw Object.assign(Error(), { status: 405 }) } })
	await create(late)
	assert.equal(late.moves.length, 1)
	const full = Object.assign(setup(), { createDirectory: async () => { throw Object.assign(Error(), { status: 507 }) } })
	await assert.rejects(create(full))
	assert.equal(full.moves.length, 0)
})

test('folder paths from links cannot leave the home folder', () => {
	assert.equal(folderPath('Work//Scans/'), '/Work/Scans')
	assert.throws(() => folderPath('/Work/../Other'))
})
