// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'

const { NC_URL, NC_USER, NC_PASSWORD, NC_PRIVATE_FOLDER_ID, NC_PRIVATE_MESSAGE_ID, NC_PRIVATE_BOX_ID } = process.env
assert.ok(NC_URL && NC_USER && NC_PASSWORD && NC_PRIVATE_FOLDER_ID && NC_PRIVATE_MESSAGE_ID && NC_PRIVATE_BOX_ID)
const browser = await chromium.launch()
try {
	const page = await browser.newPage()
	await page.goto(NC_URL + '/index.php/login')
	await page.locator('input[autocomplete=username]').fill(NC_USER)
	await page.locator('input[type=password]').first().fill(NC_PASSWORD)
	await page.locator('input[type=password]').first().press('Enter')
	await page.waitForURL(/\/apps\//)
	await page.goto(NC_URL + '/index.php/apps/filing/#%2FScans')
	await page.getByText('Watch folder', { exact: true }).click()
	await page.getByText('Watch folder', { exact: true }).waitFor({ state: 'detached' })
	const headers = { requesttoken: await page.locator('head').getAttribute('data-requesttoken') }
	const route = NC_URL + '/index.php/apps/filing/'
	const post = (endpoint, data) => page.request.post(route + endpoint, { headers, data })
	const watches = await (await page.request.get(route + 'watches', { headers })).json()
	const id = watches.find(watch => watch.path === '/Scans').id
	assert.notEqual(id, Number(NC_PRIVATE_FOLDER_ID))
	assert.equal((await post('watch', { action: 'add', id: Number(NC_PRIVATE_FOLDER_ID) })).status(), 404)
	const settings = await (await post('mail', { id, action: 'settings' })).json()
	assert.equal(settings.unavailable, undefined)
	assert.equal(settings.active, 0)
	assert.deepEqual(settings.boxes, [])
	assert.equal((await post('mail', { id, action: 'enable', box: Number(NC_PRIVATE_BOX_ID) })).status(), 400)
	assert.equal((await post('mail', { id, action: 'preview', message: Number(NC_PRIVATE_MESSAGE_ID) })).status(), 503)
	assert.equal((await post('mail', { id, action: 'import', message: Number(NC_PRIVATE_MESSAGE_ID), selected: ['test'] })).status(), 503)
	assert.ok((await post('watch', { id, action: 'remove' })).ok())
} finally {
	await browser.close()
}
