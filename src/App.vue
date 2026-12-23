<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="filing">
		<h2>{{ t('filing', 'Preview file names') }}</h2>
		<p>{{ t('filing', 'Check the names of PDFs and images in one folder. No files will be changed.') }}</p>
		<NcButton variant="primary" :disabled="busy" @click="choose">
			{{ t('filing', 'Choose folder') }}
		</NcButton>
		<div aria-live="polite">
			<p v-if="busy">{{ t('filing', 'Reading folder…') }}</p>
			<p v-else-if="failed">{{ t('filing', 'Could not read the folder. Check your access and try again.') }}</p>
			<template v-else-if="folder">
				<h3>{{ folder }}</h3>
				<p v-if="!rows.length">{{ t('filing', 'No PDF, JPEG or PNG files in this folder.') }}</p>
				<table v-else>
					<thead><tr><th>{{ t('filing', 'Current name') }}</th><th>{{ t('filing', 'Suggested name') }}</th></tr></thead>
					<tbody>
						<tr v-for="row in rows.slice(0, limit)" :key="row.basename">
							<td>{{ row.basename }}</td>
							<td>{{ row.basename === row.suggested ? t('filing', 'No change') : row.suggested }}
								<strong v-if="row.conflict">{{ t('filing', 'Name conflict') }}</strong>
							</td>
						</tr>
					</tbody>
				</table>
				<NcButton v-if="rows.length > limit" @click="limit += 50">{{ t('filing', 'Show more') }}</NcButton>
			</template>
		</div>
	</section>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import { FilePickerClosed, getFilePickerBuilder } from '@nextcloud/dialogs'
import '@nextcloud/dialogs/style.css'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import { preview } from './preview.js'

const folder = ref('')
const rows = ref<ReturnType<typeof preview>>([])
const busy = ref(false)
const failed = ref(false)
const limit = ref(50)

async function choose() {
	try {
		const path = await getFilePickerBuilder(t('filing', 'Choose folder'))
			.allowDirectories(true)
			.setNoMenu(true)
			.addMimeTypeFilter('httpd/unix-directory')
			.setMultiSelect(false)
			.build().pick()
		busy.value = true
		failed.value = false
		const entries = await getClient().getDirectoryContents(getRootPath() + '/' + path.replace(/^\/+/, ''))
		rows.value = preview(entries)
		folder.value = path || '/'
		limit.value = 50
	} catch (error) {
		if (!(error instanceof FilePickerClosed)) failed.value = true
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.filing { max-width: 850px; margin: auto; padding: 24px; overflow-wrap: anywhere; }
p, h3 { margin: 16px 0; }
table { width: 100%; table-layout: fixed; }
th, td { padding: 12px; text-align: start; white-space: normal; border-bottom: 1px solid var(--color-border); }
strong { display: block; color: var(--color-text-error); }
</style>
