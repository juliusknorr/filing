<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="filing">
		<h2>{{ t('filing', 'Preview file names') }}</h2>
		<p>{{ t('filing', 'Check the names of PDFs and images in a folder. No files will be changed.') }}</p>
		<NcButton variant="primary" :disabled="busy" @click="choose">
			{{ t('filing', 'Choose folder') }}
		</NcButton>
		<NcCheckboxRadioSwitch v-model="recursive" :disabled="busy" @update:model-value="restart">
			{{ t('filing', 'Include subfolders') }}
		</NcCheckboxRadioSwitch>
		<NcButton v-if="busy" @click="stop = true">{{ t('filing', 'Stop scan') }}</NcButton>
		<NcButton v-else-if="iterator" @click="readBatch">{{ t('filing', 'Continue scan') }}</NcButton>
		<div aria-live="polite">
			<p v-if="count">{{ t('filing', 'Folders checked: {count}. Skipped: {skipped}.', { count, skipped }) }}</p>
			<p v-if="busy">{{ t('filing', 'Reading folder…') }}</p>
			<p v-else-if="failed">{{ t('filing', 'Could not read the folder. Check your access and try again.') }}</p>
			<template v-if="folder && !failed">
				<h3>{{ folder }}</h3>
				<p v-if="!rows.length && !iterator">{{ t('filing', 'No PDF, JPEG or PNG files in this folder.') }}</p>
				<table v-if="rows.length">
					<thead><tr><th>{{ t('filing', 'Current name') }}</th><th>{{ t('filing', 'Suggested name') }}</th></tr></thead>
					<tbody>
						<tr v-for="row in rows.slice(0, limit)" :key="row.current">
							<td>{{ row.current }}</td>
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
import { ref, shallowRef, onMounted } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import { FilePickerClosed, getFilePickerBuilder } from '@nextcloud/dialogs'
import '@nextcloud/dialogs/style.css'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { scan, folderPath } from './scan.js'

const folder = ref('')
const rows = ref<Array<{ current: string, basename: string, suggested: string, conflict: boolean }>>([])
const recursive = ref(false)
const count = ref(0)
const skipped = ref(0)
const iterator = shallowRef<ReturnType<typeof scan>>()
let stop = false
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
		history.replaceState(null, '', '#' + encodeURIComponent(path))
		await start(path, recursive.value)
	} catch (error) {
		if (!(error instanceof FilePickerClosed)) failed.value = true
	}
}

function restart(include: boolean) {
	if (folder.value) start(folder.value, include)
}

async function start(path: string, include: boolean) {
	folder.value = folderPath(path)
	rows.value = []
	count.value = skipped.value = 0
	limit.value = 50
	failed.value = false
	const client = getClient()
	iterator.value = scan(folder.value, include, (dir: string) => client.getDirectoryContents(getRootPath() + dir))
	await readBatch()
}

async function readBatch() {
	if (busy.value || !iterator.value) return
	busy.value = true
	stop = false
	try {
		for (let i = 0; i < 50 && !stop; i++) {
			const result = await iterator.value.next()
			if (result.done) {
				iterator.value = undefined
				break
			}
			count.value++
			if (result.value.skipped) skipped.value++
			for (const row of result.value.rows) rows.value.push(row)
		}
	} catch {
		failed.value = true
		iterator.value = undefined
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	if (!location.hash) return
	try {
		await start(decodeURIComponent(location.hash.slice(1)), false)
	} catch {
		failed.value = true
	}
})
</script>

<style scoped>
.filing { max-width: 850px; margin: auto; padding: 24px; overflow-wrap: anywhere; }
p, h3 { margin: 16px 0; }
table { width: 100%; table-layout: fixed; }
th, td { padding: 12px; text-align: start; white-space: normal; border-bottom: 1px solid var(--color-border); }
strong { display: block; color: var(--color-text-error); }
</style>
