// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { describe, duplicates } from '../src/catalog.js'

test('local sender suggestion and document type', () => {
	assert.deepEqual(describe('2026\nMüller GmbH\nRechnungsnummer: 123'), { sender: 'Müller GmbH', kind: 'invoice' })
	assert.equal(describe('Quittung').kind, 'receipt')
})
test('exact copies and possible invoices stay distinct', () => {
	const invoice = { number: 'A-12', sender: 'Solar', digest: 'abc' }
	const result = duplicates([{ ...invoice, basename: 'a' }, { ...invoice, basename: 'b' },
		{ ...invoice, basename: 'c', digest: 'xyz' }, { ...invoice, basename: 'd', sender: 'Other', digest: null },
		{ basename: 'e' }, { basename: 'f' }])
	assert.deepEqual(result.get('a'), { exact: true, peers: ['b'] })
	assert.deepEqual(result.get('c'), { exact: false, peers: ['a', 'b'] })
	assert.equal(result.size, 3)
})
