// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { applicable, choices, following, fresh, ready, target, toRows } from '../src/inbox.js'

const document = (id, current) => ({ id, current, basename: current.split('/').pop(), etag: 'e' + id })

test('documents of several folders keep their order and get names that are free in their own folder', () => {
	const rows = toRows([document('3', 'Scans/a_b.pdf'), document('1', 'Mail/a_b.pdf'), document('2', 'Scans/a b.pdf'), document('4', 'top.png')])
	assert.deepEqual(rows.map(({ id, current, suggested, conflict }) => [id, current, suggested, conflict]), [
		['3', 'Scans/a_b.pdf', 'a b.pdf', true],
		['1', 'Mail/a_b.pdf', 'a b.pdf', false],
		['2', 'Scans/a b.pdf', 'a b.pdf', false],
		['4', 'top.png', 'top.png', false],
	])
	assert.equal(rows[0].etag, 'e3')
})

test('only documents with a folder can be filed from the list', () => {
	const row = { ...document('1', 'Scans/scan.pdf'), suggested: 'scan.pdf', conflict: false }
	const none = { ...row, place: { path: null, reason: 'none' } }
	assert.deepEqual([ready(row), ready(none), target(none)], [false, false, '/Scans'])
	assert.equal(ready({ ...none, suggested: 'Bill.pdf' }), false)
	assert.equal(applicable({ ...none, suggested: 'Bill.pdf' }), true)
	const found = { ...row, place: { path: '/Archive', reason: 'sender' } }
	assert.deepEqual([ready(found), target(found)], [true, '/Archive'])
	// The user decides against the suggestion.
	assert.deepEqual([ready({ ...found, destination: '/Scans' }), ready({ ...found, destination: '/Scans', suggested: 'Bill.pdf' })], [false, true])
	assert.equal(target({ ...found, destination: '/Other' }), '/Other')
	for (const suggested of ['../x.pdf', 'x.exe', '']) assert.equal(ready({ ...found, suggested }), false)
	// A taken name only matters if the document stays.
	assert.deepEqual([applicable({ ...none, suggested: 'Bill.pdf', conflict: true }), applicable({ ...found, suggested: 'Bill.pdf', conflict: true })], [false, true])
})

test('a new folder needs a look, and a picked folder joins the suggested ones', () => {
	const options = [{ path: '/Bills', reason: 'ai' }, { path: '/Bills/Power', reason: 'ai', new: true }]
	const row = { ...document('1', 'Scans/scan.pdf'), suggested: 'scan.pdf', place: { path: null, reason: 'none', options } }
	assert.deepEqual([ready(row), fresh(row)], [false, false])
	const added = { ...row, destination: '/Bills/Power' }
	assert.deepEqual([ready(added), fresh(added), applicable(added), choices(added)], [false, true, true, options])
	assert.deepEqual([ready({ ...row, destination: '/Bills' }), fresh({ ...row, destination: '/Bills' })], [true, false])
	assert.deepEqual(choices({ ...row, destination: '/Other' }).map(option => option.reason), ['ai', 'ai', 'picked'])
})

test('the next document opens after one is filed', () => {
	assert.deepEqual([following(['b', 'c'], 0), following(['a', 'b'], 2), following([], 0)], ['b', 'b', undefined])
})
