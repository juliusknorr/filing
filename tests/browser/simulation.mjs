// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'

// Run against a watched test inbox with at least one ready document.
// Exercise the confirmation boundary without moving the test documents.
const { NC_URL, NC_USER, NC_PASSWORD, NC_FOLDER = 'Scans' } = process.env
assert.ok(NC_URL && NC_USER && NC_PASSWORD)
const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL })
try {
	const page = await browser.newPage()
	await page.goto(NC_URL + '/index.php/login')
	await page.locator('input[autocomplete=username]').fill(NC_USER)
	await page.locator('input[type=password]').first().fill(NC_PASSWORD)
	await page.locator('input[type=password]').first().press('Enter')
	await page.waitForURL(/\/apps\//)
	await page.goto(NC_URL + '/index.php/apps/filing/')
	const mutations = []
	page.on('request', request => {
		if (request.method() === 'MOVE' || (request.url().endsWith('/simulate') && request.postDataJSON()?.approval)) mutations.push(request.url())
	})
	await page.getByRole('link', { name: 'Settings', exact: true }).click()
	await page.getByRole('button', { name: 'Edit /' + NC_FOLDER, exact: true }).click()
	await page.getByRole('button', { name: /^Rules \(/ }).click()
	await page.getByRole('button', { name: 'Test rules' }).click()
	await page.getByText(/ready. No files changed/).waitFor({ timeout: 120000 })
	const apply = page.getByRole('button', { name: /File selected/ })
	assert.ok(await apply.isDisabled())
	await page.getByText('Select all ready documents').click()
	await apply.click()
	await page.getByRole('button', { name: 'Cancel', exact: true }).click()
	assert.deepEqual(mutations, [])
} finally {
	await browser.close()
}
