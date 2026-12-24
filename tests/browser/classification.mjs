// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'
import { execSync } from 'node:child_process'

// Run as a test user without a library on a disposable server with the local extraction tools and an AI provider for text.
// The provider gets four synthetic documents, unless it runs locally. Set NC_CRON to a command that runs the Classify job and the AI tasks.
// Creates the folder "Filing AI test" and removes it, its watch and its library entry at the end.
const { NC_URL, NC_USER, NC_PASSWORD, NC_SCREENSHOTS, NC_CRON } = process.env
assert.ok(NC_URL && NC_USER && NC_PASSWORD && NC_CRON)
const root = 'Filing AI test'

function pdf(lines) {
	const text = 'BT /F1 14 Tf 60 760 Td ' + lines.map(line => `(${line}) Tj 0 -22 Td `).join('') + 'ET'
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

const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL })
let cleanup
try {
	const page = await browser.newPage()
	page.setDefaultTimeout(20000)
	await page.goto(NC_URL + '/index.php/login')
	await page.locator('input[autocomplete=username]').fill(NC_USER)
	await page.locator('input[type=password]').first().fill(NC_PASSWORD)
	await page.locator('input[type=password]').first().press('Enter')
	await page.waitForURL(/\/apps\//)
	const route = NC_URL + '/index.php/apps/filing/'
	await page.goto(route)
	const headers = { requesttoken: await page.locator('head').getAttribute('data-requesttoken') }
	const post = async (endpoint, data) => (await page.request.post(route + endpoint, { headers, data })).json()
	const dav = (method, path, options = {}) => page.request.fetch(NC_URL + '/remote.php/dav/files/' + encodeURIComponent(NC_USER) + '/' + path.split('/').map(encodeURIComponent).join('/'), { method, headers, ...options })
	const folderId = async path => Number((await (await dav('PROPFIND', path, { headers: { ...headers, Depth: '0', 'Content-Type': 'application/xml' },
		data: '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' })).text()).match(/fileid>(\d+)</)[1])
	const shot = async name => NC_SCREENSHOTS && page.screenshot({ path: NC_SCREENSHOTS + '/' + name + '.png' })
	const button = name => page.getByRole('button', { name, exact: true })
	const put = async (path, lines) => assert.equal((await dav('PUT', root + path, { data: pdf(lines) })).status(), 201)

	assert.equal((await post('library', { action: 'list' })).total, 0, 'The test user already has a library')
	await dav('DELETE', root)
	for (const path of ['', '/Inbox', '/Archive', '/Archive/Internet', '/Archive/Rechnungen']) {
		assert.equal((await dav('MKCOL', root + path)).status(), 201)
	}
	const inbox = await folderId(root + '/Inbox')
	const archive = await folderId(root + '/Archive')
	cleanup = async () => {
		await post('watch', { id: inbox, action: 'remove' })
		await post('library', { action: 'remove', id: archive })
		await dav('DELETE', root)
	}
	for (const month of [1, 2, 3]) await put(`/Archive/Internet/Telekom ${month}.pdf`, ['Telekom Deutschland GmbH', 'Rechnung Internet', `2026-0${month}-05`])
	await put('/Inbox/scan_0001.pdf', ['Telekom Deutschland GmbH', 'Rechnung Internet', '2026-04-05'])
	await put('/Inbox/scan_0002.pdf', ['Malerei Sommer', 'Rechnung Anstrich', '2026-04-07'])
	await put('/Inbox/scan_0003.pdf', ['Autohaus Winter', 'Rechnung Reifen', '2026-04-09'])
	await post('watch', { id: inbox, action: 'add' })
	const open = async () => {
		await page.goto('about:blank')
		await page.goto(route + '#' + encodeURIComponent('/' + root + '/Inbox'))
		await page.getByRole('heading', { name: '/' + root + '/Inbox', exact: true }).waitFor()
		await page.getByText('scan_0003.pdf').first().waitFor()
	}
	const review = async name => {
		await page.locator('tr', { hasText: name }).getByRole('button', { name: 'Review' }).click()
		await page.getByRole('heading', { name: 'Review changes' }).waitFor()
	}

	// Without an archive in Documents, Review says what is missing.
	await open()
	await review('scan_0001.pdf')
	await page.getByText('Add your archive folders in Documents to get folder suggestions.').waitFor()
	await shot('no-library')

	// Off by default. Existing files are only sent after a confirmation with their number.
	await post('library', { action: 'add', id: archive })
	while ((await post('library', { action: 'step' })).pending);
	await open()
	const toggle = page.getByRole('checkbox', { name: 'Suggest type and name of new files with AI' })
	assert.equal(await toggle.isChecked(), false)
	assert.equal(await button('Classify existing files').count(), 0)
	await shot('off')
	await page.locator('.ai .checkbox-radio-switch__content').click()
	await button('Classify existing files').waitFor()
	assert.deepEqual(await post('proposals', { files: [inbox] }), [])
	await button('Classify existing files').click()
	const dialog = page.getByRole('dialog')
	await dialog.getByText('Send the text of 3 files to your AI provider?').waitFor()
	await page.waitForTimeout(400)
	await shot('confirm')
	await dialog.getByRole('button', { name: 'Cancel' }).click()
	await dialog.waitFor({ state: 'detached' })
	assert.equal(await page.getByText('3 files waiting').count(), 0)
	await button('Classify existing files').click()
	await dialog.getByRole('button', { name: 'Send' }).click()
	await page.getByText('AI suggestions on: 3 files waiting').waitFor()
	await button('Classify existing files').waitFor({ state: 'detached' })
	await shot('waiting')

	// The user already changed one name. The suggestion does not replace it.
	await review('scan_0003.pdf')
	await page.getByLabel('New name').fill('Mine.pdf')
	await button('Previous').click()
	// The document that is open right now gets its suggestion when the user leaves it.
	execSync(NC_CRON, { stdio: 'inherit' })
	await page.waitForTimeout(16000)
	assert.equal(await page.getByLabel('New name').inputValue(), 'scan 0002.pdf')
	await button('Back to list').click()
	await page.getByText('Suggested by AI').nth(1).waitFor({ timeout: 40000 })
	assert.equal(await page.getByText('Suggested by AI').count(), 2)
	await page.locator('tr', { hasText: 'scan_0003.pdf' }).getByText('Mine.pdf').waitFor()
	await shot('suggested')

	// The sender decides the folder, otherwise a folder named after the type. Both are outside the inbox.
	await review('scan_0001.pdf')
	await page.getByText('3 of 3 documents from Telekom Deutschland GmbH are here').waitFor()
	await page.getByText(`/${root}/Archive/Internet`, { exact: true }).waitFor()
	await page.getByText('Suggested by AI. Check it before you apply it.').waitFor()
	await page.waitForTimeout(1000)
	await shot('review-sender')
	await button('Next').click()
	await page.getByText('The folder name matches: Invoice').waitFor()
	await page.getByText(`/${root}/Archive/Rechnungen`, { exact: true }).waitFor()
	await page.waitForTimeout(1000)
	await shot('review-type')
	assert.equal((await dav('HEAD', root + '/Inbox/scan_0002.pdf')).status(), 200, 'Nothing moved without a click')
	const name = await page.getByLabel('New name').inputValue()
	await button('Move and rename').click()
	await page.getByText('Moved to ').waitFor()
	assert.equal((await dav('HEAD', `${root}/Archive/Rechnungen/${name}`)).status(), 200)

	await page.setViewportSize({ width: 390, height: 844 })
	await open()
	assert.ok(await page.locator('.ai').evaluate(el => el.scrollWidth <= el.clientWidth))
	await page.waitForTimeout(600)
	await shot('inbox-390')

	// Switching off removes the stored suggestions.
	await page.locator('.ai .checkbox-radio-switch__content').click()
	await page.getByText('AI suggestions on').first().waitFor({ state: 'detached' })
	await open()
	assert.equal(await page.getByText('Suggested by AI').count(), 0)
	console.log('Suggestions requested, shown, applied and switched off')
} finally {
	await cleanup?.()
	await browser.close()
}
