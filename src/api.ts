// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { generateUrl } from '@nextcloud/router'
import { getRequestToken } from '@nextcloud/auth'

export async function api(endpoint: string, body?: object) {
	const result = await fetch(generateUrl('/apps/filing/' + endpoint), {
		method: body ? 'POST' : 'GET',
		headers: { requesttoken: getRequestToken() ?? '', 'Content-Type': 'application/json', Accept: 'application/json' },
		body: JSON.stringify(body),
	})
	if (!result.ok) throw Error('Could not update Filing')
	return result.json()
}
