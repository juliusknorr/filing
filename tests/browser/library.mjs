// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'

// Use a populated test library with more than 50 documents, two document types, at least two identical files
// and a known phrase in extracted text.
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

	// Duplicates anywhere in the library, compared side by side.
	const shot = name => process.env.NC_SCREENSHOTS && page.screenshot({ path: process.env.NC_SCREENSHOTS + '/' + name + '.png' })
	for (const [name, width, height] of [['desktop', 1280, 900], ['narrow', 390, 844]]) {
		// The navigation is collapsed on narrow screens.
		await page.setViewportSize({ width: 1280, height: 900 })
		await page.reload()
		await page.getByRole('link', { name: 'Documents', exact: true }).click()
		await page.setViewportSize({ width, height })
		await rows.first().waitFor()
		if (name === 'narrow') await button('Filters (0)').click()
		pending = library(body => body.filters?.duplicates === '1')
		await page.locator('.filters').getByText('Duplicates', { exact: true }).click()
		const { documents, total } = await pending
		assert.ok(documents.length > 1 && documents.length < start.total && total === null)
		assert.ok(documents.every(doc => ['exact', 'possible'].includes(doc.duplicate)))
		await page.locator('small.duplicate').nth(documents.length - 1).waitFor()
		assert.equal(await rows.count(), documents.length)
		await shot('list-' + name)
		const doc = documents.find(item => item.duplicate === 'exact')
		pending = library(body => body.action === 'detail' && body.id === doc.id)
		await rows.nth(documents.indexOf(doc)).click()
		const { copies } = await pending
		// Identical files come first, possible duplicates last.
		const copy = copies.at(name === 'desktop' ? 0 : -1)
		assert.ok(copies.length && copies.every(item => item.id !== doc.id && item.path))
		await page.getByRole('link', { name: 'Open ' + copy.path + ' in Files' }).waitFor()
		await shot('details-' + name)
		await button('Compare with ' + copy.path).click()
		const dialog = page.getByRole('dialog', { name: 'Compare documents' })
		await dialog.getByText(copy.duplicate === 'exact' ? 'Both files have identical content.' : 'Both documents have the same sender and reference.').waitFor()
		for (const [i, { path, id }] of [doc, copy].entries()) {
			const side = dialog.getByRole('region', { name: path, exact: true })
			assert.match(await side.getByRole('link').getAttribute('href'), new RegExp('/f/' + id + '$'))
			await side.locator('canvas, img').first().waitFor()
			assert.equal(await dialog.getByRole('row', { name: /^Folder/ }).getByRole('cell').nth(i).textContent(), path.slice(0, path.lastIndexOf('/')) || '/')
		}
		assert.ok(await dialog.locator('.compare').evaluate(el => el.scrollWidth <= el.clientWidth))
		assert.equal(await page.getByRole('button', { name: /delete|remove|move/i }).count(), 0)
		await page.waitForTimeout(500)
		await shot('compare-' + name)
		await page.keyboard.press('Escape')
		await dialog.waitFor({ state: 'hidden' })
	}
} finally {
	await browser.close()
}
