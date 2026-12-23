// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { scan, folderPath } from '../src/scan.js'

const dir = basename => ({ type: 'directory', basename })
const pdf = { type: 'file', basename: 'A_B.pdf' }

test('subfolders require opt-in and do not load ahead', async () => {
	const calls = []
	const list = async path => {
		calls.push(path)
		return path === '/' ? [pdf, dir('Bills')] : [pdf]
	}
	const direct = scan('/', false, list)
	await direct.next()
	assert.equal((await direct.next()).done, true)
	const nested = scan('/', true, list)
	await nested.next()
	assert.deepEqual(calls, ['/', '/'])
	const row = (await nested.next()).value.rows[0]
	assert.equal(row.current, 'Bills/A_B.pdf')
	assert.equal(row.conflict, false)
})

test('inaccessible children are skipped without exposing siblings', async () => {
	const calls = []
	const result = scan('/Work', true, async path => {
		calls.push(path)
		if (path !== '/Work') throw Error('unavailable')
		return [dir('Private'), dir('../Other'), dir('.hidden'), dir('..')]
	})
	await result.next()
	assert.equal((await result.next()).value.skipped, true)
	assert.equal((await result.next()).done, true)
	assert.deepEqual(calls, ['/Work', '/Work/Private'])
	assert.throws(() => folderPath('/Work/../Other'))
})

test('root read errors surface instead of reporting an empty preview', async () => {
	await assert.rejects(scan('/Work', true, async () => { throw Error('denied') }).next(), /denied/)
})
