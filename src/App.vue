<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="filing">
		<template v-if="selected">
			<div class="bar">
				<NcButton :disabled="working" @click="review(-1)">{{ t('filing', 'Back to list') }}</NcButton>
				<span>{{ t('filing', 'Document {index} of {total}', { index: index + 1, total: rows.length }) }}</span>
				<NcButton :disabled="working || index === 0" @click="review(index - 1)">{{ t('filing', 'Previous') }}</NcButton>
				<NcButton :disabled="working || index + 1 >= rows.length" @click="review(index + 1)">{{ t('filing', 'Next') }}</NcButton>
			</div>
			<div class="review">
				<DocumentPreview :key="selected.current + selected.etag"
					:path="fullPath" :name="selected.basename" :id="selected.id" :etag="selected.etag" />
				<div class="details">
					<h2>{{ t('filing', 'Review changes') }}</h2>
					<h3>{{ t('filing', 'Current name') }}</h3>
					<p>{{ selected.basename }}</p>
					<NcTextField v-model="selected.suggested" :disabled="working" :label="t('filing', 'New name')" @update:model-value="selected.conflict = false" />
					<strong v-if="!moving && selected.conflict">{{ t('filing', 'Name conflict') }}</strong>
					<strong v-else-if="!validName(selected.basename, selected.suggested)">{{ t('filing', 'Use a valid name and keep the original extension.') }}</strong>
					<h3>{{ t('filing', 'Current folder') }}</h3>
					<p>{{ fullPath.slice(0, -selected.basename.length) }}</p>
					<h3>{{ t('filing', 'Destination') }}</h3>
					<p>{{ destination }}</p>
					<template v-if="recommendation && !selected.destination">
						<p>{{ t('filing', 'Matching words in this folder or its documents: {words}', { words: recommendation.words }) }}</p>
					</template>
					<div class="bar">
						<NcButton :disabled="working" @click="chooseDestination">{{ t('filing', 'Change folder') }}</NcButton>
						<NcButton v-if="moving" :disabled="working" @click="selected.destination = parent(selected)">{{ t('filing', 'Keep here') }}</NcButton>
					</div>
					<p v-if="selected.category">{{ selected.category }}</p>
					<p v-if="hasText">{{ hasOcr ? t('filing', 'Classify sends this document to your configured OCR and AI providers.') : t('filing', 'Classify sends only the file name to your configured AI provider.') }}</p>
					<div class="bar">
						<NcButton v-if="hasText" :disabled="working" @click="analyse(selected)">{{ t('filing', 'Classify') }}</NcButton>
						<NcButton variant="primary" :disabled="working || (!moving && (selected.conflict || selected.basename === selected.suggested)) || !validName(selected.basename, selected.suggested)" @click="change(selected, selected.suggested, false, destination)">
							{{ moving ? (selected.basename === selected.suggested ? t('filing', 'Move') : t('filing', 'Move and rename')) : t('filing', 'Rename') }}
						</NcButton>
					</div>
					<p role="status">{{ message }}</p>
					<NcButton v-if="last" :disabled="working" @click="change(last.row, last.original, true)">
						{{ last.moved ? t('filing', 'Undo move of {name}', { name: last.row.basename }) : t('filing', 'Undo rename of {name}', { name: last.row.basename }) }}
					</NcButton>
				</div>
			</div>
		</template>
		<template v-else>
			<h2>{{ t('filing', 'Preview file names') }}</h2>
			<p>{{ t('filing', 'Check the names of PDFs and images in a folder. Review a document to choose where to file it.') }}</p>
			<NcButton variant="primary" :disabled="busy || working" @click="choose">
				{{ t('filing', 'Choose folder') }}
			</NcButton>
			<NcCheckboxRadioSwitch v-model="recursive" :disabled="busy || working" @update:model-value="restart">
				{{ t('filing', 'Include subfolders') }}
			</NcCheckboxRadioSwitch>
			<NcButton v-if="busy" @click="stop = true">{{ t('filing', 'Stop scan') }}</NcButton>
			<NcButton v-else-if="iterator && !working" @click="readBatch">{{ t('filing', 'Continue scan') }}</NcButton>
			<p v-if="!hasText">{{ t('filing', 'AI classification needs a Nextcloud text provider. You can rename files manually.') }}</p>
			<p v-else-if="hasOcr">{{ t('filing', 'Classify sends this document to your configured OCR and AI providers. Review the suggestion before renaming.') }}</p>
			<p v-else>{{ t('filing', 'Classify sends only the file name to your configured AI provider. OCR is unavailable.') }}</p>
			<p role="status">{{ message }}</p>
			<NcButton v-if="last" :disabled="busy || working" @click="change(last.row, last.original, true)">
				{{ last.moved ? t('filing', 'Undo move of {name}', { name: last.row.basename }) : t('filing', 'Undo rename of {name}', { name: last.row.basename }) }}
			</NcButton>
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
							<tr v-for="(row, position) in rows.slice(0, limit)" :key="row.current">
								<td>{{ row.current }}
									<NcButton :disabled="busy || working" @click="review(position)">{{ t('filing', 'Review') }}</NcButton>
									<p v-if="row.category">{{ row.category }}</p>
									<NcButton v-if="hasText" :disabled="busy || working" @click="analyse(row)">
										{{ t('filing', 'Classify') }}
									</NcButton>
								</td>
								<td>
									<NcTextField v-model="row.suggested" :label="t('filing', 'New name')" :disabled="busy || working" @update:model-value="row.conflict = false" />
									<strong v-if="row.conflict">{{ t('filing', 'Name conflict') }}</strong>
									<strong v-else-if="!validName(row.basename, row.suggested)">{{ t('filing', 'Use a valid name and keep the original extension.') }}</strong>
									<NcButton :disabled="busy || working || row.conflict || row.basename === row.suggested || !validName(row.basename, row.suggested)" @click="change(row, row.suggested)">
										{{ t('filing', 'Rename') }}
									</NcButton>
								</td>
							</tr>
						</tbody>
					</table>
					<NcButton v-if="rows.length > limit" @click="limit += 50">{{ t('filing', 'Show more') }}</NcButton>
				</template>
			</div>
		</template>
	</section>
</template>

<script setup lang="ts">
import { parent, suggest } from './destinations.js'
import DocumentPreview from './DocumentPreview.vue'
import { computed, ref, shallowRef, onMounted } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import { FilePickerClosed, getFilePickerBuilder } from '@nextcloud/dialogs'
import '@nextcloud/dialogs/style.css'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { scan, folderPath } from './scan.js'

import NcTextField from '@nextcloud/vue/components/NcTextField'
import { classify, metadata, ocr, rename, sameRevision, text, validName } from './filing.js'
import { request, run } from './tasks'

type Row = { destination?: string, current: string, basename: string, suggested: string, conflict: boolean, category?: string, id: string, etag: string }
const working = ref(false)
const message = ref('')
const last = ref<{ row: Row, original: string, folder: string, moved: boolean }>()
const hasText = ref(false)
const hasOcr = ref(false)
const root = () => getRootPath() + '/'

async function change(row: Row, name: string, undo = false, target = parent(row)) {
	if (working.value || busy.value) return
	working.value = true
	message.value = ''
	try {
		const original = row.basename
		const previous = parent(row)
		if (undo && last.value) target = last.value.folder
		const moved = previous !== target
		const updated = await rename(getClient(), root(), row, name, target)
		Object.assign(row, updated, { destination: target })
		last.value = undo ? undefined : { row, original, folder: previous, moved }
		message.value = moved ? t('filing', 'Moved to {path}', { path: '/' + updated.current }) : t('filing', 'Renamed to {name}', { name })
	} catch (error) {
		message.value = error instanceof Error && error.message === 'Unsupported folder'
			? t('filing', 'Choose a private folder on your own storage. Shared files and mounts cannot be moved.')
			: t('filing', 'Could not verify the change. Check Files for changes or a name conflict before trying again.')
	} finally {
		working.value = false
	}
}

async function analyse(row: Row) {
	if (working.value || busy.value) return
	working.value = true
	message.value = t('filing', 'Classifying…')
	try {
		const client = getClient()
		const check = async () => sameRevision(row, (await client.stat(root() + row.current, metadata)).data)
		if (!await check()) throw Error('Stale')
		const suggestion = await classify(row, run, hasOcr.value)
		if (!await check()) throw Error('Stale')
		Object.assign(row, suggestion, { conflict: false })
		message.value = t('filing', 'Review the suggested name before renaming.')
	} catch {
		message.value = t('filing', 'Classification unavailable or file changed. No changes were applied.')
	} finally {
		working.value = false
	}
}

const folder = ref('')
const rows = ref<Row[]>([])
const index = ref(-1)
const selected = computed(() => rows.value[index.value])
const fullPath = computed(() => '/' + selected.value.current)
const folders = new Set<string>()
const seen = new Set<string>()
const recommendation = computed(() => suggest(selected.value, folders, rows.value))
const destination = computed(() => selected.value.destination ?? recommendation.value?.path ?? parent(selected.value))
const moving = computed(() => destination.value !== parent(selected.value))

async function chooseDestination() {
	try {
		selected.value.destination = folderPath(await pickFolder())
	} catch (error) {
		if (!(error instanceof FilePickerClosed)) message.value = t('filing', 'Could not select the destination.')
	}
}

function review(position: number) {
	index.value = position
	message.value = ''
}

const recursive = ref(false)
const count = ref(0)
const skipped = ref(0)
const iterator = shallowRef<ReturnType<typeof scan>>()
let stop = false
const busy = ref(false)
const failed = ref(false)
const limit = ref(50)

function pickFolder() {
	return getFilePickerBuilder(t('filing', 'Choose folder'))
		.allowDirectories(true)
		.setNoMenu(true)
		.addMimeTypeFilter('httpd/unix-directory')
		.setMultiSelect(false)
		.setButtonFactory(nodes => [{
			label: t('filing', 'Use this folder'),
			variant: 'primary',
			disabled: nodes.length !== 1,
			// The picker resolves pick() with the selected path after the callback.
			callback: () => undefined,
		}])
		.build().pick()
}

async function choose() {
	try {
		const path = await pickFolder()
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
	folders.clear()
	seen.clear()
	folders.add(folder.value)
	last.value = undefined
	message.value = ''
	rows.value = []
	count.value = skipped.value = 0
	limit.value = 50
	failed.value = false
	const client = getClient()
	iterator.value = scan(folder.value, include, (dir: string) => client.getDirectoryContents(getRootPath() + dir, metadata).then(response => response.data))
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
			for (const path of result.value.folders ?? []) folders.add(path)
			for (const row of result.value.rows) {
				const current = (folder.value === '/' ? '' : folder.value.slice(1) + '/') + row.current
				if (!seen.has(row.id)) rows.value.push({ ...row, current })
				seen.add(row.id)
			}
		}
	} catch {
		failed.value = true
		iterator.value = undefined
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	request('tasktypes').then(({ types }) => {
		hasText.value = Boolean(types[text])
		hasOcr.value = Boolean(types[ocr])
	}).catch(() => { hasText.value = false })
	if (!location.hash) return
	try {
		await start(decodeURIComponent(location.hash.slice(1)), false)
	} catch {
		failed.value = true
	}
})
</script>

<style scoped>
.filing { max-width: 1200px; margin: auto; padding: 24px; overflow-wrap: anywhere; }
p, h3 { margin: 16px 0; }
table { width: 100%; table-layout: fixed; }
th, td { padding: 12px; text-align: start; white-space: normal; border-bottom: 1px solid var(--color-border); }
strong { display: block; color: var(--color-text-error); }
.review { display: grid; grid-template-columns: minmax(0, 1.65fr) minmax(300px, 1fr); gap: 24px; }
.bar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
.bar span { margin-inline-start: auto; }
.details h3 { font-weight: bold; margin-bottom: 4px; }
.details p { margin-top: 4px; }
@media (max-width: 740px) {
	.review { grid-template-columns: minmax(0, 1fr); gap: 12px; }
	.filing { padding: 12px; }
}
</style>
