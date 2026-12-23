// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { shallowRef } from 'vue'

/** The user's saved filters. Every server answer replaces the whole list. */
export const saved = shallowRef([])

export const filterLink = id => '#filter/' + id
export const documentLink = id => '#document/' + id

/** Folder links are encoded paths and start with a slash, so they never match. */
export function parseLink(hash) {
	const [, kind, id] = /^#(filter|document)\/([0-9a-f]+)$/.exec(hash) ?? []
	if (kind === 'filter') return { filter: id }
	return kind && /^\d+$/.test(id) ? { document: Number(id) } : null
}

/** The saved filter showing exactly this view. Prefers the opened one if several are equal. */
export function matching(list, view, opened) {
	const key = ({ search, filters, oldest }) => JSON.stringify([search, Boolean(oldest), Object.entries(filters).sort()])
	const equal = list.filter(item => key(item) === key(view))
	return equal.find(item => item.id === opened) ?? equal[0]
}

export const isSet = view => Boolean(view.search || view.oldest || Object.keys(view.filters).length)

export const nameTaken = (list, name, id) => list.some(item => item.id !== id && item.name.toLowerCase() === name.trim().toLowerCase())
