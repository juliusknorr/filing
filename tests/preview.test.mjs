// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { preview } from '../src/preview.js'

const file = basename => Object.freeze({ basename, type: 'file' })

test('preserves accents, dates, extension and input', () => {
	const entries = Object.freeze([file('2026-12-01__Müller   GmbH.PDF')])
	assert.equal(preview(entries)[0].suggested, '2026-12-01 Müller GmbH.PDF')
})
test('skips folders, hidden files and unsupported formats', () => {
	assert.deepEqual(preview([file('.private.pdf'), file('text.txt'), { basename: 'folder.pdf', type: 'directory' }]), [])
})
test('flags existing names including folders regardless of case', () => {
	assert.equal(preview([file('A_B.png'), { basename: 'a b.PNG', type: 'directory' }])[0].conflict, true)
})
test('detects collisions between proposals and keeps clean names', () => {
	const rows = preview([file('x_y.jpg'), file('x__y.jpg'), file('scan.jpeg')])
	assert.equal(rows[1].conflict, true)
	assert.equal(rows[2].suggested, 'scan.jpeg')
	assert.equal(rows[2].conflict, false)
})
