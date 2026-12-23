// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium } from 'playwright'
import assert from 'node:assert/strict'

// Use a test account without saved filters, with a populated library of two or more document types,
// and a phrase that finds some of its documents. Creates filters and deletes them again.
const { NC_URL, NC_USER, NC_PASSWORD, NC_LIBRARY_QUERY, NC_SCREENSHOTS } = process.env
assert.ok(NC_URL && NC_USER && NC_PASSWORD && NC_LIBRARY_QUERY)
const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL })
try {
	const page = await (await browser.newContext({ viewport: { width: 1280, height: 860 } })).newPage()
	await page.goto(NC_URL + '/index.php/login')
	await page.locator('input[autocomplete=username]').fill(NC_USER)
	await page.locator('input[type=password]').first().fill(NC_PASSWORD)
	await page.locator('input[type=password]').first().press('Enter')
	await page.waitForURL(/\/apps\//)
	const app = NC_URL + '/index.php/apps/filing/'
	const lists = []
	page.on('request', r => {
		const body = r.url().endsWith('/library') && r.postDataJSON()
		if (body?.action === 'list') lists.push(body)
	})
	const list = (action, target = page) => {
		const done = target.waitForResponse(r => r.url().endsWith('/library') && r.request().postDataJSON().action === 'list').then(r => r.json())
		return Promise.all([done, action()]).then(([data]) => data)
	}
	const button = (name, target = page) => target.getByRole('button', { name, exact: true })
	const entry = (name, target = page) => target.getByRole('link', { name, exact: true })
	const box = page.locator('.results').getByRole('searchbox')
	const current = async name => { await page.locator(`a[aria-current=page][title="${name}"]`).waitFor(); assert.equal(await page.locator('a[aria-current=page]').count(), 1) }
	const hash = () => page.evaluate(() => location.hash)
	const shot = async name => {
		if (!NC_SCREENSHOTS) return
		await page.waitForTimeout(500)
		await page.screenshot({ path: `${NC_SCREENSHOTS}/${name}.png` })
	}
	const save = async (name, target = page) => {
		await button('Save filter', target).click()
		await target.getByRole('dialog').getByRole('textbox', { name: 'Name' }).fill(name)
		await target.getByRole('dialog').getByRole('button', { name: 'Save', exact: true }).click()
	}
	const post = body => page.evaluate(async ([url, body]) => {
		const token = document.head.dataset.requesttoken
		const result = await fetch(url, { method: 'POST', headers: { requesttoken: token, 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
		return [result.status, await result.json()]
	}, [app + 'filters', body])

	// Nothing to save until something is set.
	await page.goto(app)
	const all = await list(() => entry('Documents').click())
	await page.locator('.doc').first().waitFor()
	assert.equal(await button('Save filter').count(), 0)
	const { options } = await page.evaluate(async url => (await fetch(url, { method: 'POST', body: '{"action":"options"}',
		headers: { requesttoken: document.head.dataset.requesttoken, 'Content-Type': 'application/json' } })).json(), app + 'library')
	const kind = options.kind[0]
	await list(() => box.fill(NC_LIBRARY_QUERY))
	await page.getByRole('combobox', { name: 'Document type' }).click()
	const view = await list(() => page.getByRole('option', { name: kind, exact: true }).click())
	assert.ok(view.total > 0 && view.total < all.total)
	await save('First filter')
	await current('First filter')
	const link = await hash()
	assert.match(link, /^#filter\/[0-9a-f]{16}$/)
	assert.equal(await button('Save filter').count(), 0)
	await shot('saved-filter-navigation')

	// The link restores the whole view with a single request.
	lists.length = 0
	assert.equal((await list(() => page.reload())).total, view.total)
	await current('First filter')
	assert.deepEqual(lists.map(({ search, filters }) => ({ search, filters })), [{ search: NC_LIBRARY_QUERY, filters: { kind } }])
	assert.equal(await box.inputValue(), NC_LIBRARY_QUERY)
	assert.equal(await hash(), link)

	// Documents shows everything again, and one click opens the filter.
	assert.equal((await list(() => entry('Documents').click())).total, all.total)
	await current('Documents')
	assert.equal(await box.inputValue(), '')
	assert.ok(!(await hash()).includes('filter'))
	lists.length = 0
	assert.equal((await list(() => entry('First filter').click())).total, view.total)
	await page.waitForTimeout(500)
	assert.equal(lists.length, 1)
	assert.equal(await hash(), link)

	// A changed view is no longer the saved one. Names are unique.
	await list(() => button('Newest first').click())
	await current('Documents')
	await save('FIRST filter')
	await page.getByText('A filter with this name already exists.').waitFor()
	await page.keyboard.press('Escape')

	// Another tab with an outdated list keeps this tab's filter.
	const second = await page.context().newPage()
	await second.goto(app + link)
	await second.locator('.doc').first().waitFor()
	await save('Second filter')
	await current('Second filter')
	await list(() => button('Newest first', second).click(), second)
	await list(() => second.locator('.results').getByRole('searchbox').fill(''), second)
	await save('Third filter', second)
	await entry('Third filter', second).waitFor()
	assert.ok(await entry('Second filter', second).isVisible())
	await second.close()

	// Rename keeps the link.
	const menu = async (name, action) => {
		await entry(name).hover()
		await page.locator('li').filter({ has: entry(name) }).last().getByRole('button', { name: 'Actions' }).click()
		await page.getByRole('menuitem', { name: action, exact: true }).click()
	}
	await list(() => page.goto(app + link).then(() => page.reload()))
	await menu('First filter', 'Rename')
	await page.locator('.editingContainer input').fill('Renamed filter')
	await page.keyboard.press('Enter')
	await current('Renamed filter')
	assert.equal(await hash(), link)
	await menu('Third filter', 'Delete')
	await entry('Third filter').waitFor({ state: 'detached' })

	// A value that no longer exists stays visible and can be removed.
	const [status, added] = await post({ action: 'add', name: 'Outdated', filters: { tags: 'No such tag', folder: '/No such folder' } })
	assert.equal(status, 200)
	assert.equal((await post({ action: 'add', name: 'Invalid', filters: { path: '/' } }))[0], 409)
	const outdated = '#filter/' + added.find(filter => filter.name === 'Outdated').id
	assert.equal((await list(() => page.evaluate(value => { location.hash = value }, outdated))).total, 0)
	await current('Outdated')
	await page.getByText('0 documents', { exact: true }).waitFor()
	assert.equal(await page.getByRole('alert').count(), 0)
	await page.locator('.filters').getByText('No such tag').waitFor()
	await list(() => page.locator('.filters').getByRole('button', { name: /clear/i }).first().click())
	assert.ok(await page.locator('.filters').getByText('/No such folder').isVisible())
	assert.equal((await list(() => page.locator('.filters').getByRole('button', { name: /clear/i }).first().click())).total, all.total)

	// Unified Search opens a filter and a document, also while Filing is open and after closing the same document.
	const find = async (term, name) => {
		await page.getByRole('combobox', { name: 'Apps, files, messages, and more' }).fill(term)
		const result = page.locator('a[href*="/apps/filing/#"]').filter({ hasText: name }).first()
		await result.waitFor()
		return result
	}
	const result = await find('renamed', 'Renamed filter')
	await shot('unified-search-filter')
	assert.equal((await list(() => result.click())).total, view.total)
	await current('Renamed filter')
	const name = view.documents[0].path.split('/').pop()
	const document = await find(NC_LIBRARY_QUERY, name)
	await shot('unified-search')
	await document.click()
	const details = page.locator('aside').filter({ has: page.getByRole('heading', { name: 'Details' }) })
	await details.getByText(view.documents[0].path).waitFor()
	assert.equal(await hash(), '#document/' + view.documents[0].id)
	await page.reload()
	await details.getByText(view.documents[0].path).waitFor()
	await current('Documents')
	await button('Close details').click()
	assert.ok(!(await hash()).includes('document'))
	await page.keyboard.press('Escape')
	await (await find(NC_LIBRARY_QUERY, name)).click()
	await details.getByText(view.documents[0].path).waitFor()
	await page.goto(app + '#document/999999999')
	await page.getByText('Document unavailable.').waitFor()

	// Narrow screens
	await page.setViewportSize({ width: 390, height: 844 })
	await page.goto(app + link)
	await page.reload()
	await page.locator('.doc').first().waitFor()
	assert.ok(await page.locator('.results').evaluate(el => el.scrollWidth <= el.clientWidth))
	await shot('narrow')
	await button('Open navigation').click()
	await current('Renamed filter')
	await shot('narrow-navigation')
	await list(() => entry('Second filter').click())
	await page.waitForTimeout(500)
	assert.ok(!await entry('Second filter').isVisible() || !await entry('Second filter').evaluate(el => el.getBoundingClientRect().right > 0))

	// Deleting the open filter keeps the view, so it can be saved again. Its link explains what happened.
	await page.setViewportSize({ width: 1280, height: 860 })
	const old = await hash()
	await menu('Second filter', 'Delete')
	await button('Save filter').waitFor()
	await current('Documents')
	assert.ok(!(await hash()).includes('filter'))
	await list(() => page.evaluate(value => { location.hash = value }, old))
	await page.getByText('This saved filter no longer exists.').waitFor()
} finally {
	for (const context of browser.contexts()) {
		for (const page of context.pages()) {
			await page.evaluate(async () => {
				const url = OC.generateUrl('/apps/filing/filters')
				const headers = { requesttoken: document.head.dataset.requesttoken, 'Content-Type': 'application/json' }
				for (const { id } of await (await fetch(url, { headers })).json()) {
					await fetch(url, { method: 'POST', headers, body: JSON.stringify({ action: 'delete', id }) })
				}
			}).catch(() => {})
		}
	}
	await browser.close()
}
