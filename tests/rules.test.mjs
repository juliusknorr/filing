// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { candidates, draftRule, evaluate, matches, validCondition } from '../src/rules.js'

const name = 'Telekom_Internet_December.pdf'

test('draft excludes generic tokens and supports local replay', async () => {
	assert.deepEqual(candidates(name), ['telekom', 'internet'])
	const terms = await draftRule(name, async (type, input) => {
		assert.equal(type, 'core:text2text')
		assert.ok(input.includes(name))
		return '{"words":["internet","telekom"]}'
	})
	assert.ok(matches('Internet-2027-TELEKOM.pdf', terms))
	assert.ok(!matches('Internet-TelekomXYZ.pdf', terms))
	assert.ok(!matches('Telekom.pdf', terms))
})

test('AI output cannot introduce paths, code, broad predicates or absent words', async () => {
	for (const result of ['oops', '{}', '{"words":[]}', '{"words":[".*"]}', '{"words":["acme"]}', '{"words":["internet"],"target":"/Public"}']) {
		await assert.rejects(draftRule(name, async () => result))
	}
})

test('no text task for a scan without identifying words', async () => {
	let called = false
	await assert.rejects(draftRule('scan_0042.pdf', async () => { called = true }))
	assert.equal(called, false)
})

test('document rules preserve sentence endings and match local OCR words', async () => {
	const sample = 'Müller AG.\nVersicherung.'
	assert.deepEqual(candidates(sample, true), ['müller', 'versicherung'])
	const terms = await draftRule(sample, async () => '{"words":["müller","versicherung"]}', true)
	assert.ok(matches('Versicherung / MÜLLER', terms, true))
	assert.ok(!matches('Versicherungen Müller', terms, true))
})

for (const { title, match, conditions, name, text, expected } of JSON.parse(readFileSync(new URL('./rule-cases.json', import.meta.url)))) {
	test('preview agrees with the server: ' + title, () => {
		const rule = { match, conditions: conditions.map(([field, op, value]) => ({ field, op, value })) }
		assert.equal(evaluate(rule, name, text), expected)
	})
}

test('editor rejects the conditions the server rejects', () => {
	const valid = (field, op, value) => validCondition({ field, op, value })
	assert.ok(valid('name', 'starts', 'Telekom_'))
	assert.ok(valid('text', 'excludes', ' Mahnung  Storno '))
	for (const condition of [['name', 'starts', 'ab'], ['text', 'starts', 'Telekom'], ['name', 'contains', ''],
		['name', 'contains', '.*'], ['text', 'contains', 'aaa bbb ccc ddd eee'], ['text', 'excludes', 'a'.repeat(41)]]) {
		assert.ok(!valid(...condition), condition.join(' '))
	}
})
