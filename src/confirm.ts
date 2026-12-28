// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { getDialogBuilder } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'

/** Closing the dialog counts as no. showConfirmation() from the library never answers in that case. */
export async function confirm(name: string, text: string, label: string) {
	let confirmed = false
	await getDialogBuilder(name).setText(text).setButtons([
		{ label: t('filing', 'Cancel'), callback: () => {} },
		{ label, variant: 'primary', callback: () => { confirmed = true } },
	]).build().show().catch(() => {})
	return confirmed
}
