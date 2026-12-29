// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { applyProposals, classify, ocr, rename, runTask, text, validName } from '../src/filing.js'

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

test('OCR uses file ID and the server writes the instructions', async () => {
	const answer = '{"category":"invoice","title":"Invoice 123","folders":["/Bills",5]}'
	for (const output of [answer, '```json\n' + answer + '\n```']) {
		const result = await classify(row, async (type, input) => {
			if (type === ocr) {
				assert.deepEqual(input, [42])
				return ['Invoice 123']
			}
			assert.equal(type, text)
			assert.equal(input, 'Classify: Invoice 123')
			return output
		}, true, async input => 'Classify: ' + input)
		assert.deepEqual(result, { category: 'invoice', suggested: 'Invoice 123.pdf', folders: ['/Bills'] })
	}
})

test('filename mode never runs OCR and rejects unsafe AI output', async () => {
	for (const output of ['invalid', '{"category":"delete","title":"X"}', '{"category":"letter","title":"../X"}']) {
		await assert.rejects(classify(row, async (type, input) => {
			assert.equal(type, text)
			assert.match(input, /scan.pdf/)
			return output
		}, false, async input => input))
	}
})

test('Nextcloud tasks are polled by their ID and deleted afterwards, also when they fail', async () => {
	const calls = []
	const answer = result => async (path, body, method) => {
		calls.push([method, path])
		if (path === 'schedule') {
			assert.deepEqual(body, { appId: 'filing', type: text, input: { input: 'prompt' } })
			return { task: { id: 8, status: 'STATUS_SCHEDULED' } }
		}
		if (method === 'DELETE') throw Error('Not deleted')
		return { task: { id: 8, ...result } }
	}
	const done = answer({ status: 'STATUS_SUCCESSFUL', output: { output: 'answer' } })
	assert.equal(await runTask(done, text, 'prompt', async () => {}), 'answer')
	assert.deepEqual(calls, [[undefined, 'schedule'], [undefined, 'task/8'], ['DELETE', 'task/8']])
	await assert.rejects(runTask(answer({ status: 'STATUS_FAILED' }), text, 'prompt', async () => {}), /Task incomplete/)
	assert.deepEqual(calls.at(-1), ['DELETE', 'task/8'])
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

test('background suggestions fill untouched rows of the same revision only', () => {
	const row = (id, more = {}) => ({ id, etag: 'a', basename: 'scan.pdf', suggested: 'scan.pdf', conflict: true, ...more })
	const ready = (id, more = {}) => ({ id, state: 'ready', revision: 'a', category: 'invoice', title: 'Telekom Rechnung', folders: ['/Bills'], ...more })
	const rows = [row('1'), row('2', { touched: true, suggested: 'Mine.pdf' }), row('3'), row('4'), row('5'), row('6'), row('7', { category: 'letter' }), row('8')]
	applyProposals(rows, [ready('1'), ready('2'), ready('3', { revision: 'b' }), ready('4', { title: '../x' }), ready('5', { category: 'virus' }),
		{ id: '6', state: 'failed', revision: '', category: null, title: null }, ready('7'), ready('8')], ({ id }) => id === '8')
	assert.deepEqual(rows.map(item => item.suggested), ['Telekom Rechnung.pdf', 'Mine.pdf', 'scan.pdf', 'scan.pdf', 'scan.pdf', 'scan.pdf', 'scan.pdf', 'scan.pdf'])
	// Folders also help with a name from the user, but only for the same content.
	assert.deepEqual([rows[0].folders, rows[1].folders, rows[2].folders, rows[7].folders], [['/Bills'], ['/Bills'], undefined, undefined])
	const waiting = [row('11'), row('12')]
	applyProposals(waiting, [ready('11', { state: 'queued', title: null, folders: [] }), ready('12', { state: 'failed', title: null, folders: [] })])
	assert.deepEqual(waiting.map(item => item.waiting), [true, false])
	// The open or ticked document gets it later.
	applyProposals(rows, [ready('8')])
	assert.equal(rows[7].suggested, 'Telekom Rechnung.pdf')
	assert.deepEqual([rows[0].ai, rows[0].category, rows[0].conflict], [true, 'invoice', false])

	const again = [row('9'), row('10', { etag: 'b' })]
	applyProposals(again, [ready('9', { state: 'queued' }), ready('10', { state: 'queued' })])
	assert.deepEqual(again.map(item => item.suggested), ['Telekom Rechnung.pdf', 'scan.pdf'])
})
