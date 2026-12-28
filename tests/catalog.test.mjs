// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { differences } from '../src/catalog.js'

test('differences between two documents', () => {
	assert.deepEqual(differences({ name: 'a.pdf', number: 'A-1', amount: null }, { name: 'b.pdf', number: 'A-1' }), [
		{ key: 'name', values: ['a.pdf', 'b.pdf'], different: true },
		{ key: 'number', values: ['A-1', 'A-1'], different: false },
		{ key: 'amount', values: ['', ''], different: false },
	])
})
