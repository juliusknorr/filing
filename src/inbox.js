// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { parent } from './destinations.js'
import { validName } from './filing.js'
import { preview } from './preview.js'

/** Rows with a default name for the documents from the server, in the same order. Names only collide within a folder. */
export function toRows(documents) {
	const folders = new Map()
	for (const { id, basename, current, etag } of documents) {
		const folder = parent({ basename, current })
		folders.set(folder, [...(folders.get(folder) ?? []), { basename, etag, type: 'file', props: { fileid: id } }])
	}
	const names = new Map([...folders.values()].flatMap(preview).map(row => [row.id, row]))
	return documents.map(({ id, current }) => ({ ...names.get(id), current }))
}

/** Picked by the user or suggested. Undefined if nothing was found, so the document stays where it is. */
export const suggestedFolder = row => row.destination ?? row.place?.path ?? undefined
export const target = row => suggestedFolder(row) ?? parent(row)

/** Whether filing would create the shown folder. */
export const fresh = row => Boolean(row.place?.options?.some(option => option.new && option.path === suggestedFolder(row)))

/** The suggested folders, and the one the user picked instead. */
export function choices(row) {
	const options = row.place?.options ?? []
	return row.destination === undefined || options.some(({ path }) => path === row.destination) ? options : [...options, { path: row.destination, reason: 'picked' }]
}

/** Whether applying the shown name and folder would change something. */
export function applicable(row) {
	return validName(row.basename, row.suggested) && (target(row) !== parent(row) || (row.suggested !== row.basename && !row.conflict))
}

/** The list only files documents that have a folder. The others need a look first, and so does a new folder. */
export const ready = row => suggestedFolder(row) !== undefined && !fresh(row) && applicable(row)

/** The document to open after the one at this position is gone. */
export const following = (rows, position) => rows[Math.min(position, rows.length - 1)]
