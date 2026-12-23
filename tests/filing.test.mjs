// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { classify, ocr, rename, runTask, text, validName } from '../src/filing.js'

const row = { basename: 'scan.pdf', current: 'Bills/scan.pdf', id: '42', etag: 'a' }
const stat = (id, etag) => ({ data: { props: { fileid: id }, etag } })

test('rejects directory traversal, hidden names, extension changes and oversized names', () => {
	for (const name of ['../scan.pdf', 'a/b.pdf', 'x\\y.pdf', '.x.pdf', 'scan.exe', 'ü'.repeat(130) + '.pdf']) {
		assert.equal(validName(row.basename, name), false)
	}
})

test('rename and undo require the current file ID and revision and forbid overwrite', async () => {
	const moves = []
	let etag = 'a'
	const client = {
		stat: async () => stat(42, etag),
		moveFile: async (from, to, options) => {
			assert.equal(options.overwrite, false)
			assert.equal(options.headers['If-Match'], '"' + etag + '"')
			moves.push([from, to])
			etag += 'b'
		},
	}
	const updated = await rename(client, '/', row, 'bill.pdf')
	await rename(client, '/', updated, row.basename)
	assert.deepEqual(moves, [['/Bills/scan.pdf', '/Bills/bill.pdf'], ['/Bills/bill.pdf', '/Bills/scan.pdf']])
	for (const changed of [stat(43, 'a'), stat(42, 'edited')]) {
		await assert.rejects(rename({ ...client, stat: async () => changed }, '/', row, 'bill.pdf'), /Stale/)
	}
	assert.equal(moves.length, 2)
})

test('propagates a destination conflict without retrying', async () => {
	let attempts = 0
	await assert.rejects(rename({
		stat: async () => stat(42, 'a'),
		moveFile: async () => { attempts++; throw Error('412') },
	}, '/', row, 'taken.pdf'), /412/)
	assert.equal(attempts, 1)
})

test('OCR uses file ID and text classifier sees late page evidence', async () => {
	const result = await classify(row, async (type, input) => {
		if (type === ocr) {
			assert.deepEqual(input, [42])
			return ['x'.repeat(10000) + 'Invoice 123']
		}
		assert.equal(type, text)
		assert.match(input, /Invoice 123/)
		return '{"category":"invoice","title":"Invoice 123"}'
	}, true)
	assert.deepEqual(result, { category: 'invoice', suggested: 'Invoice 123.pdf' })
})

test('filename mode never runs OCR and rejects unsafe AI output', async () => {
	for (const output of ['invalid', '{"category":"delete","title":"X"}', '{"category":"letter","title":"../X"}']) {
		await assert.rejects(classify(row, async (type, input) => {
			assert.equal(type, text)
			assert.match(input, /scan.pdf/)
			return output
		}, false))
	}
})

test('Nextcloud task polling uses the scheduled ID and stops on failure', async () => {
	const result = await runTask(async (path, body) => {
		if (path === 'schedule') {
			assert.deepEqual(body, { appId: 'filing', type: text, input: { input: 'prompt' } })
			return { task: { id: 8, status: 'STATUS_SCHEDULED' } }
		}
		assert.equal(path, 'task/8')
		return { task: { status: 'STATUS_SUCCESSFUL', output: { output: 'answer' } } }
	}, text, 'prompt', async () => {})
	assert.equal(result, 'answer')
	await assert.rejects(runTask(async () => ({ task: { status: 'STATUS_FAILED' } }), text, 'prompt'))
})

test('write intent is durable before MOVE and a failed write stops the operation', async () => {
	const events = []
	const client = {
		stat: async () => stat(42, 'a'),
		moveFile: async () => events.push('move'),
	}
	await assert.rejects(rename(client, '/', row, 'new.pdf', '/Bills', async () => {
		throw Error('history unavailable')
	}), /history unavailable/)
	assert.deepEqual(events, [])
	await rename(client, '/', row, 'new.pdf', '/Bills', async path => events.push(path))
	assert.deepEqual(events, ['Bills/new.pdf', 'move'])
})
