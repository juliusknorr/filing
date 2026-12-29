// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import { open, pdf } from './support.mjs'

// Run as a test user without watched folders and without a library, on a server with the local extraction tools. AI is not used.
// Creates the folder "Filing inbox test" and removes it, its watches and its library entry at the end.
const root = 'Filing inbox test'
const { browser, page, route, errors, post, dav, button, folderId, exists, shot, go, pick, fits } = await open()
let cleanup
try {
	assert.equal((await post('library', { action: 'list' })).total, 0, 'The test user already has a library')
	await dav('DELETE', root)
	for (const path of ['', '/Scans', '/Mail', '/Loose', '/Archive', '/Archive/Internet', '/Archive/Other']) {
		assert.equal((await dav('MKCOL', root + path)).status(), 201)
	}
	const watched = []
	const archive = await folderId(root + '/Archive')
	cleanup = async () => {
		for (const id of watched) await post('watch', { id, action: 'remove' })
		await post('library', { action: 'remove', id: archive })
		await dav('DELETE', root)
	}
	for (const path of ['Scans', 'Mail', 'Loose']) watched.push(await folderId(root + '/' + path))
	const put = async (path, lines) => assert.equal((await dav('PUT', root + path, { data: pdf(lines) })).status(), 201)
	for (const month of [1, 2, 3]) await put(`/Archive/Internet/Telekom ${month}.pdf`, ['Telekom Deutschland GmbH', 'Rechnung Internet', `2026-0${month}-05`])
	await put('/Scans/Telekom_April.pdf', ['Telekom Deutschland GmbH'])
	await put('/Scans/Telekom_May.pdf', ['Telekom Deutschland GmbH'])
	await put('/Mail/Telekom_1.pdf', ['Telekom Deutschland GmbH', 'The name is taken'])
	await put('/Mail/note.pdf', ['Handwritten'])
	await put('/Loose/Telekom_June.pdf', ['Telekom Deutschland GmbH'])

	// The first folder is added from the empty Inbox.
	await page.reload()
	await page.getByText('Choose a folder to start').waitFor()
	await shot('empty')
	await button('Add folder').click()
	await pick(root + '/Scans')
	const row = name => page.locator('.row').filter({ hasText: name })
	await row('Telekom April.pdf').getByText('Needs a folder', { exact: false }).waitFor()
	// Without archive folders the document says what is missing.
	await row('Telekom April.pdf').getByRole('button', { name: 'Review' }).click()
	await page.getByText('Add your archive folders in Settings to get folder suggestions.', { exact: false }).waitFor()
	await go('Documents')
	await page.getByText('No archive folders yet').waitFor()
	await button('Open Settings').click()
	await button('Add archive folder').click()
	await pick(root + '/Archive')
	await button('Index now').click()
	await page.getByText('3 documents searchable', { exact: true }).waitFor({ timeout: 60000 })
	await post('watch', { id: watched[1], action: 'add' })
	await shot('settings')

	// One list over both folders. Only documents with a folder can be ticked or filed.
	await page.reload()
	const internet = `/${root}/Archive/Internet`
	await row('Telekom April.pdf').getByText('→ ' + internet).waitFor()
	assert.equal(await page.locator('.row').count(), 4)
	await row('Telekom April.pdf').getByText('was Telekom_April.pdf · Scans').waitFor()
	await row('note.pdf').getByText('Needs a folder · Mail').waitFor()
	assert.ok(await row('note.pdf').getByRole('checkbox').isDisabled())
	assert.equal(await row('note.pdf').getByRole('button', { name: /^File/ }).count(), 0)
	await shot('list')

	// One document, and back.
	await row('Telekom April.pdf').getByRole('button', { name: 'File Telekom April.pdf' }).click()
	const toast = page.locator('.toastify').last()
	await toast.getByText('Filed to ' + internet).waitFor()
	assert.ok(await exists(root + '/Archive/Internet/Telekom April.pdf'))
	assert.equal(await row('Telekom April.pdf').count(), 0)
	await shot('filed')
	await toast.getByRole('button', { name: 'Undo' }).click()
	await row('Telekom April.pdf').getByText('→ ' + internet).waitFor()
	assert.ok(await exists(root + '/Scans/Telekom_April.pdf'))

	// Ticked documents only. A taken name stays with the reason.
	const tick = async name => {
		await row(name).locator('.checkbox-radio-switch').click()
		await page.waitForFunction(name => [...document.querySelectorAll('.row')].find(row => row.textContent.includes(name))?.querySelector('input').checked, name)
	}
	await tick('Telekom April.pdf')
	await tick('Telekom 1.pdf')
	await shot('ticked')
	await button('File 2 documents').click()
	await row('Telekom 1.pdf').getByRole('alert').waitFor()
	await page.locator('.toastify').getByText('1 document was not filed.').waitFor()
	assert.ok(await exists(root + '/Archive/Internet/Telekom April.pdf'))
	assert.ok(await exists(root + '/Scans/Telekom_May.pdf'), 'A document that was not ticked')
	assert.ok(await exists(root + '/Mail/Telekom_1.pdf'))
	await shot('conflict')
	await page.locator('.toastify').getByRole('button', { name: 'Undo' }).click()
	await row('Telekom April.pdf').waitFor()
	await page.locator('.all').click()
	await button('File 3 documents').waitFor()
	await page.locator('.all').click()
	assert.equal(await page.getByRole('button', { name: /^File \d/ }).count(), 0)

	// Review keeps a draft while the user looks elsewhere, and opens the next document afterwards.
	await row('note.pdf').getByRole('button', { name: 'Review' }).click()
	await page.locator('.review canvas').waitFor()
	assert.ok(await button('File').isDisabled(), 'Nothing to change yet')
	await page.getByLabel('Name', { exact: true }).fill('Garden plan.pdf')
	await page.getByText(`Stays in /${root}/Mail`).waitFor()
	await page.locator('.panel button[type=submit]:enabled').waitFor()
	// The document changes meanwhile: the reason and the typed name stay.
	const content = await (await dav('GET', root + '/Mail/note.pdf')).body()
	assert.equal((await dav('PUT', root + '/Mail/note.pdf', { data: Buffer.concat([content, Buffer.from('\n')]) })).status(), 204)
	await Promise.all([page.waitForResponse('**/apps/filing/inbox'), button('File').click()])
	await page.waitForTimeout(1200)
	await page.locator('.panel').getByRole('alert').getByText('Not filed.').waitFor()
	assert.equal(await page.getByLabel('Name', { exact: true }).inputValue(), 'Garden plan.pdf')
	await page.getByText(`Stays in /${root}/Mail`).waitFor()
	await go('Documents')
	await page.locator('.doc').first().waitFor()
	await go('Inbox')
	assert.equal(await page.getByLabel('Name', { exact: true }).inputValue(), 'Garden plan.pdf')
	await button('Other folder …').click()
	await pick(root + '/Archive/Other')
	assert.ok(await page.getByRole('radio', { name: `/${root}/Archive/Other` }).isChecked())
	await button('More actions').click()
	for (const name of ['Create rule', 'Keep in this folder', 'Open original']) await page.getByRole('menuitem', { name }).waitFor()
	await shot('review')
	await page.keyboard.press('Escape')
	const position = Number((await page.locator('.position').innerText()).split(' ')[0])
	await button('File').click()
	await page.locator('.toastify').last().getByText(`Filed to /${root}/Archive/Other`).waitFor()
	assert.ok(await exists(root + '/Archive/Other/Garden plan.pdf'))
	await page.getByText(`${Math.min(position, 3)} of 3`, { exact: true }).waitFor()
	assert.notEqual(await page.getByLabel('Name', { exact: true }).inputValue(), 'Garden plan.pdf')

	// A rule starts from the document and leads back to it.
	const name = await page.getByLabel('Name', { exact: true }).inputValue()
	await button('More actions').click()
	await page.getByRole('menuitem', { name: 'Create rule' }).click()
	await page.getByRole('heading', { name: 'New rule' }).waitFor()
	await page.locator('.rule .bar b').getByText(internet, { exact: true }).waitFor()
	await button('Cancel').click()
	assert.equal(await page.getByLabel('Name', { exact: true }).inputValue(), name)

	// Narrow screens show the form first.
	await page.setViewportSize({ width: 390, height: 844 })
	await page.waitForTimeout(500)
	await fits('.review')
	assert.ok(await button('File').evaluate(el => el.getBoundingClientRect().bottom < innerHeight))
	await shot('review-390')
	await button('Back to Inbox').click()
	await fits('.filing')
	await shot('list-390')
	await page.setViewportSize({ width: 1280, height: 800 })

	// History undoes older actions, and the document waits again.
	await go('History')
	const event = page.locator('.event').filter({ hasText: 'Garden plan.pdf' }).first()
	await event.getByRole('button', { name: 'Undo' }).click()
	await page.getByText('Moved back to').waitFor()
	await shot('history')
	await go('Inbox')
	await row('note.pdf').waitFor()

	// The menu in Files opens one folder. It can be watched from there.
	await page.goto('about:blank')
	await page.goto(route + '#' + encodeURIComponent(`/${root}/Loose`))
	await page.getByRole('heading', { name: `/${root}/Loose`, exact: true }).waitFor()
	await row('Telekom June.pdf').getByText('→ ' + internet).waitFor()
	assert.equal(await page.locator('.row').count(), 1)
	await shot('folder')
	await button('Watch folder').click()
	await button('Watch folder').waitFor({ state: 'detached' })
	await button('Show all watched folders').click()
	await page.waitForFunction(() => document.querySelectorAll('.row').length === 5)
	assert.equal(await page.evaluate(() => location.hash), '')

	// A held key files one document, not the list.
	const moves = []
	page.on('request', request => request.method() === 'MOVE' && moves.push(request.url()))
	await page.locator('.row .act').filter({ hasText: 'File' }).first().focus()
	const end = Date.now() + 4000
	while (Date.now() < end) {
		await page.keyboard.down('Enter')
		await page.waitForTimeout(60)
	}
	await page.keyboard.up('Enter')
	assert.equal(moves.length, 1, 'A held key')
	if (await button('Back to Inbox').isVisible()) await button('Back to Inbox').click()

	// More documents on the server follow at once when all shown ones are filed.
	await page.route('**/apps/filing/inbox', request => request.continue({ postData: JSON.stringify({ ...request.request().postDataJSON(), limit: 1 }) }))
	await page.reload()
	const first = page.locator('.row')
	await page.waitForFunction(() => document.querySelectorAll('.row').length === 1)
	const title = await first.locator('b').innerText()
	await first.locator('.act').filter({ hasText: title === 'note.pdf' ? 'Review' : 'File' }).click()
	if (title !== 'note.pdf') await page.waitForFunction(name => document.querySelector('.row b')?.textContent !== name && document.querySelector('.row b'), title, { timeout: 5000 })
	await page.unroute('**/apps/filing/inbox')

	// A failed request is repeated.
	await page.route('**/apps/filing/inbox', request => request.fulfill({ status: 500, body: '' }))
	await page.reload()
	await page.getByText('Could not load the Inbox.').waitFor()
	await page.unroute('**/apps/filing/inbox')
	await page.locator('.row').first().waitFor({ timeout: 20000 })

	// Stop watching asks first, because it deletes the rules.
	await go('Settings')
	const folder = page.locator('.watch').filter({ hasText: '/Loose' })
	await folder.getByRole('button', { name: /^Edit/ }).click()
	await button('Stop watching').click()
	const dialog = page.getByRole('dialog')
	await dialog.getByRole('button', { name: 'Close' }).click()
	await dialog.waitFor({ state: 'detached' })
	await button('Stop watching').click()
	await dialog.getByRole('button', { name: 'Stop watching' }).click()
	await folder.waitFor({ state: 'detached' })
	assert.deepEqual(errors, [])
	console.log('Documents listed, filed, undone and reviewed')
} catch (error) {
	await shot('error')
	throw error
} finally {
	await cleanup?.()
	await browser.close()
}
