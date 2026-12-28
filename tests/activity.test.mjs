// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { historyRow, latestByFile, mergeRows } from '../src/activity.js'

const event = { id: 8, file_id: 17, target_path: 'Bills/Invoice.pdf', revision: 'r1', reverses: 0 }
const row = historyRow(event)

test('only the last action on a file can be undone', () => {
	const undo = { ...event, id: 9, reverses: '8' }
	assert.equal(latestByFile([undo, event]).get('17'), undo)
})

test('live refresh retains drafts for unchanged documents and drops stale data', () => {
	const draft = { ...row, suggested: 'Draft.pdf' }
	const added = { ...row, id: '29' }
	assert.deepEqual(mergeRows([draft], [row, added]), [draft, added])
	assert.deepEqual(mergeRows([draft], [added]), [added])
	const changed = { ...row, etag: 'new' }
	assert.deepEqual(mergeRows([draft], [changed]), [changed])
	const failed = { ...draft, problem: 'Not filed.', destination: '/Archive' }
	assert.deepEqual(mergeRows([failed], [changed]), [{ ...changed, problem: 'Not filed.', destination: '/Archive' }])
	assert.deepEqual(mergeRows([{ ...failed, touched: true }], [changed]), [{ ...changed, problem: 'Not filed.', destination: '/Archive', suggested: 'Draft.pdf', touched: true }])
})
