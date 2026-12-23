// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { describe, differences, duplicates } from '../src/catalog.js'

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
test('differences between two documents', () => {
	assert.deepEqual(differences({ name: 'a.pdf', number: 'A-1', amount: null }, { name: 'b.pdf', number: 'A-1' }), [
		{ key: 'name', values: ['a.pdf', 'b.pdf'], different: true },
		{ key: 'number', values: ['A-1', 'A-1'], different: false },
		{ key: 'amount', values: ['', ''], different: false },
	])
})
