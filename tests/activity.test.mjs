// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { historyRow, isFiled, latestByFile, mergeRows } from '../src/activity.js'

const event = { id: 8, file_id: 17, target_path: 'Bills/Invoice.pdf', revision: 'r1', reverses: 0 }
const row = historyRow(event)

test('history only marks the exact filed file and revision complete', () => {
	const latest = latestByFile([event])
	assert.equal(isFiled(row, latest), true)
	for (const change of [{ id: '18' }, { etag: 'r2' }, { current: 'Inbox/Invoice.pdf' }]) {
		assert.equal(isFiled({ ...row, ...change }, latest), false)
	}
})

test('an undo supersedes the older filing action', () => {
	const undo = { ...event, id: 9, reverses: '8' }
	assert.equal(isFiled(row, latestByFile([undo, event])), false)
})

test('live refresh retains drafts for unchanged documents and drops stale data', () => {
	const draft = { ...row, suggested: 'Draft.pdf' }
	const added = { ...row, id: '29' }
	assert.deepEqual(mergeRows([draft], [row, added]), [draft, added])
	assert.deepEqual(mergeRows([draft], [added]), [added])
	const changed = { ...row, etag: 'new' }
	assert.deepEqual(mergeRows([draft], [changed]), [changed])
})
