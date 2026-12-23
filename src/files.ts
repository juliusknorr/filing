// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

import { FileType, Permission, registerFileAction } from '@nextcloud/files'
import { isPublicShare } from '@nextcloud/sharing/public'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import icon from '../img/app.svg?raw'

registerFileAction({
	id: 'filing-preview',
	displayName: () => t('filing', 'Preview names in Filing'),
	iconSvgInline: () => icon.replace('white', 'currentColor'),
	enabled: ({ nodes }) => !isPublicShare() && nodes.length === 1
		&& nodes[0].type === FileType.Folder
		&& nodes[0].root.startsWith('/files/')
		&& Boolean(nodes[0].permissions & Permission.READ),
	async exec({ nodes }) {
		window.location.assign(generateUrl('/apps/filing/') + '#' + encodeURIComponent(nodes[0].path))
		return null
	},
})
