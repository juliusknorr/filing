// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { documentLink, filterLink, isSet, matching, nameTaken, parseLink } from '../src/savedFilters.js'

test('links to filters and documents are told apart from folder links', () => {
	assert.deepEqual(parseLink(filterLink('00ff12')), { filter: '00ff12' })
	assert.deepEqual(parseLink(documentLink(42)), { document: 42 })
	for (const hash of ['', '#', '#document/', '#document/4a', '#filter/../x', '#filter/1/2', '#' + encodeURIComponent('/filter/12'), '#/document/12']) {
		assert.equal(parseLink(hash), null, hash)
	}
})

test('a saved filter is active only while the view is unchanged', () => {
	// The server returns an empty object as a list.
	const list = [
		{ id: 'a', search: 'tax', filters: { kind: 'Invoice', sender: 'Acme' }, oldest: false },
		{ id: 'b', search: 'x', filters: [], oldest: true },
		{ id: 'c', search: 'x', filters: [], oldest: true },
	]
	assert.equal(matching(list, { search: 'tax', filters: { sender: 'Acme', kind: 'Invoice' }, oldest: false }).id, 'a')
	assert.equal(matching(list, { search: 'tax', filters: { sender: 'Acme' }, oldest: false }), undefined)
	assert.equal(matching(list, { search: 'tax', filters: { sender: 'Acme', kind: 'Invoice' }, oldest: true }), undefined)
	assert.equal(matching(list, { search: 'x', filters: {}, oldest: true }).id, 'b')
	assert.equal(matching(list, { search: 'x', filters: {}, oldest: true }, 'c').id, 'c')
	assert.equal(matching(list, { search: 'x', filters: {}, oldest: true }, 'a').id, 'b')
})

test('only a changed view can be saved, under a free name', () => {
	assert.ok(!isSet({ search: '', filters: {}, oldest: false }))
	assert.ok(isSet({ search: 'x', filters: {}, oldest: false }))
	assert.ok(isSet({ search: '', filters: { kind: 'Invoice' }, oldest: false }))
	assert.ok(isSet({ search: '', filters: {}, oldest: true }))
	const list = [{ id: 'a', name: 'Tax' }]
	assert.ok(nameTaken(list, ' TAX '))
	assert.ok(!nameTaken(list, 'TAX', 'a'))
	assert.ok(!nameTaken(list, 'Taxes'))
})
