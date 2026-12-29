// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import { api } from './api'
import { rename } from './filing.js'

export type Moved = { id: string, current: string, basename: string, etag: string }

/** Moves or renames a file. The history knows about it before it happens. Not verified means that somebody else changed the file meanwhile. */
export async function move(file: Moved, name: string, folder: string, reverses = 0, create = false) {
	let event = 0
	const row: Moved = await rename(getClient(), getRootPath() + '/', file, name, folder, async (target: string) => {
		event = (await api('prepare', { fileId: Number(file.id), source: file.current, target, revision: file.etag, reverses })).id
	}, create)
	return { row, event, verified: await api('finish', { id: event }).then(() => true, () => false) }
}

export function problem(error: unknown) {
	return error instanceof Error && error.message === 'Unsupported folder'
		? t('filing', 'Choose a private folder on your own storage. Shared files and mounts cannot be moved.')
		: t('filing', 'Not filed. The file may have changed, or the name is taken in this folder.')
}
