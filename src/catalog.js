// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

export function describe(text) {
	const sender = text.split(/\r?\n/).map(line => line.trim()).find(line => /\p{L}/u.test(line))?.slice(0, 80) || ''
	const kind = /\b(invoice|rechnung|rechnungsnummer|rechnungsnr)\b/i.test(text) ? 'invoice'
		: /\b(receipt|quittung|kassenbon)\b/i.test(text) ? 'receipt'
			: /\b(contract|vertrag)\b/i.test(text) ? 'contract' : 'other'
	return { sender, kind }
}

export function duplicates(files) {
	const exact = new Map()
	const possible = new Map()
	const result = new Map()
	for (const file of files) {
		const { digest, sender, number } = file
		if (digest) {
			if (!exact.has(digest)) exact.set(digest, [])
			exact.get(digest).push(file)
		}
		if (sender && number) {
			const key = JSON.stringify([sender, number]).toLowerCase()
			if (!possible.has(key)) possible.set(key, [])
			possible.get(key).push(file)
		}
	}
	for (const groups of [possible, exact]) {
		for (const group of groups.values()) {
			if (group.length < 2) continue
			for (const file of group) {
				const peers = group.filter(peer => peer !== file).map(peer => peer.basename)
				result.set(file.basename, { exact: groups === exact, peers })
			}
		}
	}
	return result
}

/** Fields of two documents in the order of the first one. A missing value equals an empty one. */
export function differences(left, right) {
	return Object.keys(left).map(key => {
		const values = [left[key], right[key]].map(value => String(value ?? ''))
		return { key, values, different: values[0] !== values[1] }
	})
}
