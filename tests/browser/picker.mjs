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
	console.log('Folder preview opened')
} finally {
	await browser.close()
}
