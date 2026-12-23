// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'

// Use a populated test library with a known phrase in extracted text.
const { NC_URL, NC_USER, NC_PASSWORD, NC_LIBRARY_QUERY } = process.env
assert.ok(NC_URL && NC_USER && NC_PASSWORD && NC_LIBRARY_QUERY)
const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL })
try {
	const page = await browser.newPage()
	await page.goto(NC_URL + '/index.php/login')
	await page.locator('input[autocomplete=username]').fill(NC_USER)
	await page.locator('input[type=password]').first().fill(NC_PASSWORD)
	await page.locator('input[type=password]').first().press('Enter')
	await page.waitForURL(/\/apps\//)
	await page.goto(NC_URL + '/index.php/apps/filing/')
	const button = name => page.getByRole('button', { name, exact: true })
	const search = async () => {
		await page.getByRole('link', { name: 'Documents', exact: true }).click()
		const ready = page.waitForResponse(r => r.url().endsWith('/library') && r.request().postDataJSON().search === NC_LIBRARY_QUERY)
		await page.getByRole('searchbox').fill(NC_LIBRARY_QUERY)
		const result = await (await ready).json()
		assert.ok(result.documents.length)
		assert.ok(result.documents.every(doc => !('text' in doc)))
		return result.documents.map(doc => doc.id).sort()
	}
	const first = await search()
	await button('Grid view').click()
	await page.locator('.grid .doc').first().click()
	await button('Edit metadata').click()
	await button('Cancel').click()
	await page.reload()
	assert.deepEqual(await search(), first)
	await page.setViewportSize({ width: 390, height: 844 })
	await page.locator('.doc').first().waitFor()
	assert.ok(await page.locator('.results').evaluate(el => el.scrollWidth <= el.clientWidth))
} finally {
	await browser.close()
}
