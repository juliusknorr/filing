// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'

// Run against a watched test inbox with room for one more rule and a destination folder in the root.
// The rule matches names starting with "Filing rule test " only and is removed at the end.
const { NC_URL, NC_USER, NC_PASSWORD, NC_FOLDER = 'Scans', NC_TARGET, NC_SCREENSHOTS } = process.env
assert.ok(NC_URL && NC_USER && NC_PASSWORD && NC_TARGET)
const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL })
let cleanup
try {
	const page = await browser.newPage()
	await page.goto(NC_URL + '/index.php/login')
	await page.locator('input[autocomplete=username]').fill(NC_USER)
	await page.locator('input[type=password]').first().fill(NC_PASSWORD)
	await page.locator('input[type=password]').first().press('Enter')
	await page.waitForURL(/\/apps\//)
	await page.goto(NC_URL + '/index.php/apps/filing/')
	const headers = { requesttoken: await page.locator('head').getAttribute('data-requesttoken') }
	const route = NC_URL + '/index.php/apps/filing/'
	const post = (endpoint, data) => page.request.post(route + endpoint, { headers, data })
	const inbox = async () => (await (await page.request.get(route + 'watches', { headers })).json()).find(watch => watch.path === '/' + NC_FOLDER)
	const stored = async () => (await inbox()).rules.find(rule => rule.conditions[0].value === 'Filing rule test ')
	cleanup = async () => {
		const rule = await stored()
		if (rule) await post('rule', { id: (await inbox()).id, remove: rule.generation })
	}
	const button = name => page.getByRole('button', { name, exact: true })
	const shot = async name => NC_SCREENSHOTS && page.screenshot({ path: NC_SCREENSHOTS + '/' + name + '.png', fullPage: true })
	const fits = async selector => assert.ok(await page.locator(selector).first().evaluate(el => el.scrollWidth <= el.clientWidth))
	const openRules = async () => {
		await page.getByRole('link', { name: 'Settings', exact: true }).click()
		await page.getByRole('button', { name: 'Edit /' + NC_FOLDER, exact: true }).click()
		await page.getByRole('button', { name: /^Rules \(/ }).click()
	}

	await cleanup()
	const others = (await inbox()).rules
	await openRules()
	const section = page.locator('.rule-list')
	await section.getByRole('button', { name: 'Add rule' }).click()

	// A simple rule needs a value and a destination only.
	const conditions = page.locator('.condition')
	const save = button('Enable automatic filing')
	const match = page.locator('.rule .match')
	await conditions.first().waitFor()
	assert.equal(await conditions.count(), 1)
	await conditions.nth(0).getByRole('textbox').fill('Filing rule test ')
	assert.ok(await save.isDisabled())
	await button('Choose destination').click()
	const dialog = page.getByRole('dialog').last()
	await dialog.getByText(NC_TARGET, { exact: true }).first().click()
	await dialog.getByRole('button', { name: 'Use this folder' }).click()
	await page.locator('.rule .bar b').getByText('/' + NC_TARGET, { exact: true }).waitFor()
	assert.ok(await save.isEnabled())
	assert.equal(await match.count(), 0)
	await shot('simple')

	const choose = async (select, label) => {
		await select.locator('.vs__dropdown-toggle').click()
		await page.getByRole('option').filter({ hasText: label }).click()
	}
	await button('Add condition').click()
	assert.ok(await save.isDisabled())
	await conditions.nth(1).getByRole('textbox').fill('invoice')
	await choose(match, 'Any condition')
	await button('Add condition').click()
	await choose(conditions.nth(2), 'Text does not contain')
	await conditions.nth(2).getByRole('textbox').fill('reminder draft')
	await page.getByLabel(/^Priority/).fill('10')
	assert.ok(await save.isDisabled())
	await page.getByLabel(/^Priority/).fill('7')
	await shot('editor')
	await page.setViewportSize({ width: 390, height: 844 })
	await fits('.rule')
	await shot('editor-390')
	await save.click()
	const item = section.locator('article').filter({ hasText: 'Filing rule test' })
	await item.getByText('draft, reminder').waitFor()
	await fits('.rule-list article')
	await shot('list-390')
	await page.setViewportSize({ width: 1280, height: 800 })
	await item.getByText('Priority 7').waitFor()
	await shot('list')

	const rule = await stored()
	assert.deepEqual([rule.match, rule.priority, rule.enabled], ['any', 7, true])
	assert.deepEqual(rule.conditions.slice(1), [
		{ field: 'name', op: 'contains', value: 'invoice' },
		{ field: 'text', op: 'excludes', value: 'draft reminder' },
	])

	// Switching a rule off survives a reload and rejects edits opened before.
	const id = (await inbox()).id
	const toggled = page.waitForResponse(response => response.url().endsWith('/toggle'))
	await item.locator('.checkbox-radio-switch').click()
	assert.equal((await toggled).status(), 200)
	await page.reload()
	await openRules()
	await item.waitFor()
	assert.equal(await item.getByLabel('Rule enabled').isChecked(), false)
	assert.equal((await post('toggle', { id, generation: rule.generation, enabled: true })).status(), 409)
	assert.equal((await post('rule', { id, replace: rule.generation, conditions: rule.conditions, target: rule.target })).status(), 409)
	const current = await stored()
	assert.equal((await post('rule', { id, replace: current.generation, conditions: rule.conditions.slice(2), target: rule.target })).status(), 400)

	// Editing keeps the switch and the other rules untouched.
	await item.getByRole('button', { name: 'Edit rule' }).click()
	await conditions.first().waitFor()
	assert.equal(await conditions.count(), 3)
	await conditions.nth(1).getByRole('button', { name: 'Remove condition' }).click()
	await button('Save changes').click()
	await item.waitFor()
	const edited = await stored()
	assert.deepEqual([edited.match, edited.enabled, edited.conditions.length], ['all', false, 2])
	assert.deepEqual((await inbox()).rules.filter(({ generation }) => generation !== edited.generation), others)
	await item.getByRole('button', { name: 'Remove rule' }).click()
	await item.getByRole('button', { name: 'Remove', exact: true }).click()
	await item.waitFor({ state: 'detached' })
	assert.deepEqual((await inbox()).rules, others)
	console.log('Rule conditions saved, switched and removed')
} finally {
	await cleanup?.()
	await browser.close()
}
