// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import { execSync } from 'node:child_process'
import { open, pdf } from './support.mjs'

// Run as a test user without a library on a disposable server with the local extraction tools and an AI provider for text.
// The provider gets four synthetic documents, unless it runs locally. Set NC_CRON to a command that runs the Classify job and the AI tasks.
// Creates the folder "Filing AI test" and removes it, its watch and its library entry at the end.
const { NC_CRON } = process.env
assert.ok(NC_CRON)
const root = 'Filing AI test'
const { browser, page, post, dav, button, folderId, exists, shot, go, fits } = await open()
let cleanup
try {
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
	const put = async (path, lines) => assert.equal((await dav('PUT', root + path, { data: pdf(lines) })).status(), 201)
	for (const month of [1, 2, 3]) await put(`/Archive/Internet/Telekom ${month}.pdf`, ['Telekom Deutschland GmbH', 'Rechnung Internet', `2026-0${month}-05`])
	await put('/Inbox/scan_0001.pdf', ['Telekom Deutschland GmbH', 'Rechnung Internet', '2026-04-05'])
	await put('/Inbox/scan_0002.pdf', ['Malerei Sommer', 'Rechnung Anstrich', '2026-04-07'])
	await put('/Inbox/scan_0003.pdf', ['Autohaus Winter', 'Rechnung Reifen', '2026-04-09'])
	await post('watch', { id: inbox, action: 'add' })
	const row = name => page.locator('.row').filter({ hasText: name })
	const review = name => row(name).getByRole('button', { name: new RegExp(name.slice(0, 4)) }).first().click()
	await post('library', { action: 'add', id: archive })
	while ((await post('library', { action: 'step' })).pending);

	// Off by default. Existing files are only sent after a confirmation with their number.
	await go('Settings')
	await page.reload()
	await go('Settings')
	const edit = () => page.getByRole('button', { name: `Edit /${root}/Inbox` }).click()
	await edit()
	const toggle = page.getByRole('checkbox', { name: 'Suggest type and name of new files with AI' })
	assert.equal(await toggle.isChecked(), false)
	assert.equal(await button('Classify existing files').count(), 0)
	await shot('ai-off')
	await page.locator('.edit .checkbox-radio-switch__content').click()
	await button('Classify existing files').click()
	const dialog = page.getByRole('dialog')
	await dialog.getByText('Send the text of 3 files to your AI provider?').waitFor()
	await shot('ai-confirm')
	await dialog.getByRole('button', { name: 'Cancel' }).click()
	await dialog.waitFor({ state: 'detached' })
	assert.deepEqual((await post('inbox', { limit: 50 })).proposals, [])
	await button('Classify existing files').click()
	await dialog.getByRole('button', { name: 'Send' }).click()
	await page.getByText('No rules · AI suggestions on · 3 files waiting').waitFor()
	await button('Classify existing files').click()
	await page.getByText('All files in this folder were already sent.').waitFor()
	await shot('ai-waiting')

	// The user already changed one name. The suggestion does not replace it, nor the open document.
	await go('Inbox')
	await review('scan 0003.pdf')
	await page.getByLabel('Name', { exact: true }).fill('Mine.pdf')
	await button('Back to Inbox').click()
	await review('scan 0002.pdf')
	execSync(NC_CRON, { stdio: 'inherit' })
	await page.waitForTimeout(17000)
	assert.equal(await page.getByLabel('Name', { exact: true }).inputValue(), 'scan 0002.pdf')
	await button('Back to Inbox').click()
	await page.locator('.row').getByText('Suggested by AI').nth(1).waitFor({ timeout: 40000 })
	assert.equal(await page.locator('.row').getByText('Suggested by AI').count(), 2)
	await row('Mine.pdf').getByText('was scan_0003.pdf').waitFor()

	// The sender decides the folder, otherwise a folder named after the type. Both are outside the inbox.
	await row('scan_0001.pdf').getByText(`→ /${root}/Archive/Internet`).waitFor()
	await row('scan_0002.pdf').getByText(`→ /${root}/Archive/Rechnungen`).waitFor()
	await shot('ai-suggested')
	await row('scan_0002.pdf').locator('.open').click()
	await page.getByText('The folder name matches: Invoice').waitFor()
	await page.getByText('Suggested by AI · Invoice').waitFor()
	await page.locator('.review canvas').waitFor()
	await shot('ai-review')
	assert.ok(await exists(root + '/Inbox/scan_0002.pdf'), 'Nothing moved without a click')
	const name = await page.getByLabel('Name', { exact: true }).inputValue()
	await button('File').click()
	await page.getByText('Filed to ').waitFor()
	assert.ok(await exists(`${root}/Archive/Rechnungen/${name}`))

	// A suggestion on demand. The provider must not keep the task, because it contains the document.
	const tasks = []
	page.on('request', request => request.url().includes('/taskprocessing/') && tasks.push(request.method() + ' ' + request.url().split('/taskprocessing/')[1]))
	const worker = setInterval(() => { try { execSync(NC_CRON) } catch {} }, 4000)
	await button('More actions').click()
	await page.getByRole('menuitem', { name: 'Suggest again with AI' }).click()
	await page.getByText('Check the new name before you file the document.').waitFor({ timeout: 60000 }).finally(() => clearInterval(worker))
	assert.equal(tasks[0], 'POST schedule')
	assert.match(tasks.at(-1), /^DELETE task\/\d+$/)

	await page.setViewportSize({ width: 390, height: 844 })
	await go('Settings')
	await edit()
	await fits('.settings')
	await shot('ai-390')

	// Switching off removes the stored suggestions.
	await page.locator('.edit .checkbox-radio-switch__content').click()
	await page.getByText('AI suggestions on').waitFor({ state: 'detached' })
	assert.deepEqual((await post('inbox', { limit: 50 })).proposals, [])
	console.log('Suggestions requested, shown, applied and switched off')
} catch (error) {
	await shot('error')
	throw error
} finally {
	await cleanup?.()
	await browser.close()
}
