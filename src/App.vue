<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="workspace">
		<nav :aria-label="t('filing', 'Filing')">
			<button v-for="tab in tabs" :key="tab.id" :aria-current="mode === tab.id ? 'page' : undefined"
				:disabled="working || busy || (tab.id === 'review' && !rows.length)" @click="navigate(tab.id)">
				<Icon :path="tab.icon" />{{ tab.title }}
				<span v-if="tab.id === 'inbox' && folder">{{ pending.length }}</span>
			</button>
		</nav>
		<section class="filing">
		<Browse v-if="mode === 'browse'" :initial="browsePath || folder" :pick="pickFolder" @opened="browsePath = $event" />
		<template v-else-if="selected">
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
			<div class="bar">
				<h2>{{ t('filing', 'Inbox') }}</h2>
				<NcButton variant="primary" :disabled="busy || working" @click="choose">
					<template #icon><Icon :path="mdiFolderOpenOutline" /></template>
					{{ t('filing', 'Choose folder') }}
				</NcButton>
			</div>
			<template v-if="folder">
				<div class="bar">
					<h3>{{ folder }}</h3>
					<NcCheckboxRadioSwitch v-model="recursive" :disabled="busy || working" @update:model-value="restart">
						{{ t('filing', 'Include subfolders') }}
					</NcCheckboxRadioSwitch>
					<NcButton v-if="busy" @click="stop = true">{{ t('filing', 'Stop scan') }}</NcButton>
					<NcButton v-else-if="iterator" @click="readBatch">{{ t('filing', 'Continue scan') }}</NcButton>
				</div>
				<p v-if="busy" role="status">{{ t('filing', 'Reading folder…') }}</p>
				<p v-if="skipped">{{ t('filing', 'Folders skipped: {skipped}', { skipped }) }}</p>
				<p v-if="failed">{{ t('filing', 'Could not read the folder. Check your access and try again.') }}</p>
				<p v-if="!pending.length && !busy && !failed && !iterator">{{ t('filing', 'No documents waiting for review.') }}</p>
				<table v-if="pending.length">
					<thead><tr><th>{{ t('filing', 'Document') }}</th><th>{{ t('filing', 'Suggested name') }}</th><th></th></tr></thead>
					<tbody>
						<tr v-for="row in pending.slice(0, limit)" :key="row.current">
							<td><div class="filename"><Icon :path="mdiFileDocumentOutline" /><div>{{ row.basename }}<small>{{ parent(row) }}</small></div></div></td>
							<td>{{ row.suggested === row.basename ? t('filing', 'Keep current name') : row.suggested }}
								<strong v-if="row.conflict">{{ t('filing', 'Name conflict') }}</strong>
							</td>
							<td><NcButton :disabled="busy || working" @click="review(rows.indexOf(row))">{{ t('filing', 'Review') }}</NcButton></td>
						</tr>
					</tbody>
				</table>
				<NcButton v-if="pending.length > limit" @click="limit += 50">{{ t('filing', 'Show more') }}</NcButton>
				<p role="status">{{ message }}</p>
				<NcButton v-if="last" :disabled="busy || working" @click="change(last.row, last.original, true)">
					{{ t('filing', 'Undo last change') }}
				</NcButton>
			</template>
			<p v-else>{{ t('filing', 'Choose a folder to review PDFs and images. Nothing changes until you approve it.') }}</p>

		</template>
		</section>
	</div>
</template>

<script setup lang="ts">
import { parent, suggest } from './destinations.js'
import Icon from './Icon.vue'
import Browse from './Browse.vue'
import { mdiInboxOutline, mdiFolderOpenOutline, mdiFileDocumentOutline, mdiClipboardCheckOutline } from '@mdi/js'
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

type Row = { filed?: boolean, destination?: string, current: string, basename: string, suggested: string, conflict: boolean, category?: string, id: string, etag: string }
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
		Object.assign(row, updated, { destination: target, filed: !undo })
		browsePath.value = target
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
const pending = computed(() => rows.value.filter(row => !row.filed))
const tabs = [
	{ id: 'inbox', title: t('filing', 'Inbox'), icon: mdiInboxOutline },
	{ id: 'review', title: t('filing', 'Review'), icon: mdiClipboardCheckOutline },
	{ id: 'browse', title: t('filing', 'Browse'), icon: mdiFolderOpenOutline },
]
const mode = ref('inbox')
const browsePath = ref('')
function navigate(tab: string) {
	if (tab === 'review') {
		review(index.value >= 0 ? index.value : Math.max(0, rows.value.findIndex(row => !row.filed)))
	} else {
		mode.value = tab
	}
}
const index = ref(-1)
const selected = computed(() => mode.value === 'review' ? rows.value[index.value] : undefined)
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
	mode.value = position < 0 ? 'inbox' : 'review'
	if (position >= 0) index.value = position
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
	index.value = -1
	browsePath.value = ''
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
.workspace { display: grid; grid-template-columns: 220px minmax(0, 1fr); min-height: 100%; }
nav { padding: 18px 10px; border-inline-end: 1px solid var(--color-border); }
nav button { display: flex; align-items: center; gap: 12px; width: 100%; padding: 12px 16px; background: transparent; color: var(--color-main-text); border-radius: 24px; }
nav button:hover { background: var(--color-background-hover); }
nav button[aria-current] { background: var(--color-primary-element-light); color: var(--color-primary-element-light-text); font-weight: 600; }
nav span { margin-inline-start: auto; }
nav button:disabled { opacity: .5; }
.bar h2, .bar h3 { margin: 0 auto 0 0; }
.filename { display: flex; gap: 10px; align-items: center; font-weight: 600; }
.details h2 { margin-top: 0; }
.filename svg { color: var(--color-primary-element); flex-shrink: 0; }
small, strong { display: block; font-size: 13px; font-weight: normal; color: var(--color-text-maxcontrast); }
th:last-child { width: 105px; }
td { height: 75px; }
@media (max-width: 980px) {
	.workspace { display: block; }
	nav { display: flex; padding: 6px; border: 0; }
	nav button { width: auto; gap: 6px; padding: 9px; }
}
@media (max-width: 600px) {
	td:nth-child(2), th:nth-child(2) { display: none; }
}

.filing { width: 100%; max-width: 1220px; min-width: 0; margin-inline: auto; padding: 24px; overflow-wrap: anywhere; }
p, h3 { margin: 16px 0; }
table { width: 100%; table-layout: fixed; }
th, td { padding: 12px; text-align: start; white-space: normal; border-bottom: 1px solid var(--color-border); }
strong { display: block; color: var(--color-text-error); }
.review { display: grid; grid-template-columns: minmax(0, 1.65fr) minmax(300px, 1fr); gap: 24px; }
.bar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
.bar span { margin-inline-start: auto; }
.details h3 { font-size: 15px; font-weight: bold; margin-bottom: 4px; }
.details p { margin-top: 4px; }
@media (max-width: 740px) {
	.review { grid-template-columns: minmax(0, 1fr); gap: 12px; }
	.filing { padding: 12px; }
}
</style>
