// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'

const { NC_URL, NC_USER, NC_PASSWORD, NC_FOLDER = 'Scans' } = process.env
assert.ok(NC_URL && NC_USER && NC_PASSWORD, 'Provide NC_URL, NC_USER and NC_PASSWORD')
const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL })
try {
	const page = await browser.newPage()
	await page.goto(NC_URL + '/index.php/login')
	await page.locator('input[autocomplete=username]').fill(NC_USER)
	await page.locator('input[type=password]').first().fill(NC_PASSWORD)
	await page.locator('input[type=password]').first().press('Enter')
	await page.waitForURL(/\/apps\//)
	await page.goto(NC_URL + '/index.php/apps/filing/')
	await page.getByRole('button', { name: 'Choose folder' }).click()
	const dialog = page.getByRole('dialog').last()
	await dialog.getByText(NC_FOLDER, { exact: true }).first().click()
	await dialog.getByText(NC_FOLDER, { exact: true }).first().waitFor()
	await dialog.getByRole('button', { name: 'Use this folder' }).click()
	await page.locator('.filing h3').getByText('/' + NC_FOLDER, { exact: true }).waitFor()
	if (process.env.NC_RULE_TEXT) {
		await page.getByRole('link', { name: 'Rules', exact: true }).click()
		const rule = page.locator('.rule-list article').filter({ hasText: process.env.NC_RULE_TEXT })
		await rule.getByRole('button', { name: 'Edit rule' }).click()
		await page.getByRole('button', { name: 'Save changes' }).waitFor()
		await page.getByRole('button', { name: 'Cancel', exact: true }).click()
		await rule.getByRole('button', { name: 'Remove rule' }).click()
		await rule.getByRole('button', { name: 'Cancel' }).click()
		await page.getByRole('link', { name: 'Inbox' }).click()
	}
	if (process.env.NC_REVIEW_PDF) {
		const row = page.getByRole('row').filter({ hasText: process.env.NC_REVIEW_PDF }).first()
		await row.getByRole('button', { name: 'Review', exact: true }).click()
		await page.locator('.review canvas').waitFor({ timeout: 8000 })
		assert.ok(await page.locator('canvas').evaluate(canvas => canvas.width > 300))
		await page.getByText('/' + NC_FOLDER + '/', { exact: true }).waitFor()
		const next = page.getByRole('button', { name: 'Next', exact: true })
		const previous = page.getByRole('button', { name: 'Previous', exact: true })
		const input = page.locator('.details input')
		await input.fill('Review draft.pdf')
		await page.getByRole("link", { name: "Documents", exact: true }).click()
		await page.getByRole("button", { name: "Browse folders" }).click()
		const search = page.getByRole("searchbox")
		await search.fill(process.env.NC_REVIEW_PDF)
		await page.locator("a.document").first().waitFor()
		await page.getByRole("link", { name: "Review", exact: true }).click()
		assert.equal(await input.inputValue(), "Review draft.pdf")
		if (await next.isEnabled()) {
			await next.click()
			await previous.click()
		}
		assert.equal(await input.inputValue(), 'Review draft.pdf')
		await page.setViewportSize({ width: 390, height: 800 })
		await page.locator('.review canvas').waitFor()
		assert.ok(await page.locator('.review').evaluate(el => el.clientWidth >= 300 && el.scrollWidth <= el.clientWidth))
		await page.getByRole('button', { name: 'Back to list' }).click()
		await row.waitFor()
		const menu = page.getByRole('button', { name: 'Open navigation' })
		await menu.click()
		await page.getByRole('link', { name: 'History', exact: true }).click()
		await page.getByRole('heading', { name: 'Filing history' }).waitFor()
		await menu.waitFor()
		assert.equal(await page.getByRole('link', { name: 'History', exact: true }).count(), 0)
	}
	console.log('Folder preview opened')
} finally {
	await browser.close()
}
