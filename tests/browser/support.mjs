// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'

export function pdf(lines) {
	const text = 'BT /F1 14 Tf 60 760 Td ' + lines.map(line => `(${line.replace(/[()\\]/g, '\\$&')}) Tj 0 -22 Td `).join('') + 'ET'
	const parts = ['<</Type/Catalog/Pages 2 0 R>>', '<</Type/Pages/Kids[3 0 R]/Count 1>>',
		'<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>',
		`<</Length ${text.length}>>stream\n${text}\nendstream`, '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>']
	let file = '%PDF-1.4\n'
	const offsets = parts.map((part, i) => {
		const offset = file.length
		file += `${i + 1} 0 obj${part}endobj\n`
		return String(offset).padStart(10, '0') + ' 00000 n \n'
	})
	return Buffer.from(file + `xref\n0 6\n0000000000 65535 f \n${offsets.join('')}trailer<</Size 6/Root 1 0 R>>\nstartxref\n${file.length}\n%%EOF`)
}

/** Signs in with NC_URL, NC_USER and NC_PASSWORD, and opens Filing. */
export async function open() {
	const { NC_URL, NC_USER, NC_PASSWORD, NC_SCREENSHOTS, CHROME_CHANNEL } = process.env
	assert.ok(NC_URL && NC_USER && NC_PASSWORD, 'Provide NC_URL, NC_USER and NC_PASSWORD')
	const browser = await chromium.launch({ channel: CHROME_CHANNEL })
	const page = await browser.newPage({ viewport: { width: 1280, height: 800 } })
	page.setDefaultTimeout(20000)
	const errors = []
	page.on('pageerror', error => errors.push(error))
	await page.goto(NC_URL + '/index.php/login')
	await page.locator('input[autocomplete=username]').fill(NC_USER)
	await page.locator('input[type=password]').first().fill(NC_PASSWORD)
	await page.locator('input[type=password]').first().press('Enter')
	await page.waitForURL(/\/apps\//)
	const route = NC_URL + '/index.php/apps/filing/'
	await page.goto(route)
	const headers = { requesttoken: await page.locator('head').getAttribute('data-requesttoken') }
	const dav = (method, path, options = {}) => page.request.fetch(NC_URL + '/remote.php/dav/files/' + encodeURIComponent(NC_USER) + '/' + path.split('/').map(encodeURIComponent).join('/'), { method, headers, ...options })
	const button = name => page.getByRole('button', { name, exact: true })
	return {
		browser, page, route, errors, dav, button,
		post: async (endpoint, data) => (await page.request.post(route + endpoint, { headers, data })).json(),
		folderId: async path => Number((await (await dav('PROPFIND', path, { headers: { ...headers, Depth: '0', 'Content-Type': 'application/xml' },
			data: '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' })).text()).match(/fileid>(\d+)</)[1]),
		exists: async path => (await dav('HEAD', path)).status() === 200,
		shot: async name => {
			if (!NC_SCREENSHOTS) return
			await page.waitForTimeout(600)
			await page.screenshot({ path: NC_SCREENSHOTS + '/' + name + '.png' })
		},
		/** Opens the entry in the navigation, also on narrow screens. */
		go: async name => {
			// It opens and closes with an animation.
			await page.waitForTimeout(500)
			if (await button('Open navigation').isVisible()) await button('Open navigation').click()
			await page.getByRole('link', { name, exact: true }).click()
		},
		pick: async path => {
			const dialog = page.getByRole('dialog').last()
			for (const part of path.split('/')) await dialog.getByText(part, { exact: true }).first().click()
			await dialog.getByRole('button', { name: path.split('/').pop(), exact: true }).first().waitFor()
			await dialog.getByRole('button', { name: 'Use this folder' }).click()
			await dialog.waitFor({ state: 'detached' })
		},
		fits: async selector => assert.ok(await page.locator(selector).first().evaluate(el => el.scrollWidth <= el.clientWidth), selector + ' is too wide'),
	}
}
