// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

import { generateOcsUrl } from '@nextcloud/router'
import { runTask } from './filing.js'

export async function request(path: string, body?: object) {
	const response = await fetch(generateOcsUrl('/taskprocessing/' + path), {
		method: body ? 'POST' : 'GET',
		headers: { 'OCS-APIRequest': 'true', Accept: 'application/json', 'Content-Type': 'application/json' },
		body: JSON.stringify(body),
	})
	if (!response.ok) throw Error('Task request failed')
	return (await response.json()).ocs.data
}

export function run(type: string, input: unknown) {
	return runTask(request, type, input, () => new Promise(resolve => setTimeout(resolve, 2000)))
}
