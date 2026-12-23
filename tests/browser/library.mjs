// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'

// Use a populated test library with more than 50 documents, two document types and a known phrase in extracted text.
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
	// Paging, filters and sorting run on the server.
	const library = match => page.waitForResponse(r => r.url().endsWith('/library') && match(r.request().postDataJSON())).then(r => r.json())
	const rows = page.locator('.doc')
	let pending = library(body => body.action === 'list')
	const choices = library(body => body.action === 'options')
	await page.getByRole('link', { name: 'Documents', exact: true }).click()
	const start = await pending
	assert.equal(start.documents.length, 50)
	assert.ok(start.total > 50)
	await rows.nth(49).waitFor()
	assert.equal(await rows.count(), 50)
	await page.getByText(start.total + ' documents', { exact: true }).waitFor()
	pending = library(body => body.offset === 50)
	await button('Show more').click()
	const more = await pending
	assert.ok(more.documents.length)
	await rows.nth(50).waitFor()
	assert.equal(await rows.count(), 50 + more.documents.length)
	pending = library(body => body.oldest === true)
	await button('Newest first').click()
	assert.ok(((await pending).documents[0].date ?? '') <= (start.documents[0].date ?? ''))
	const { kind } = (await choices).options
	assert.ok(kind.length > 1)
	pending = library(body => body.filters?.kind === kind[0])
	await page.getByRole('combobox', { name: 'Document type' }).click()
	await page.getByRole('option', { name: kind[0], exact: true }).click()
	const filtered = await pending
	assert.ok(filtered.total < start.total && filtered.documents.every(doc => doc.kind === kind[0]))
	await page.getByText(filtered.total + ' documents', { exact: true }).waitFor()
	if (process.env.NC_SCREENSHOT) await page.screenshot({ path: process.env.NC_SCREENSHOT })
	await page.reload()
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
