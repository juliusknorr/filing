<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="Filing">
		<NcAppNavigation>
			<template #list>
				<NcAppNavigationItem v-for="tab in tabs" :key="tab.id" :name="tab.title"
					:active="!active && (mode === tab.id || (mode === 'browse' && tab.id === 'documents'))" :allow-collapse="tab.id === 'documents'" open :inert="busy || working || (tab.id === 'review' && !rows.length)"
					@click.prevent="navigate(tab.id)">
					<template #icon><Icon :path="tab.icon" /></template>
					<template v-if="tab.id === 'inbox' && folder" #counter>
						<NcCounterBubble :count="pending.length" :active="mode === tab.id" />
					</template>
					<template v-if="tab.id === 'documents' && saved.length" #default>
						<SavedFilters :active="active" @open="showDocuments" />
					</template>
				</NcAppNavigationItem>
			</template>
		</NcAppNavigation>
		<NcAppContent>
		<section class="filing">
		<Documents v-if="mode === 'documents' && ready" v-model:active="active" v-model:opened="opened" :target="target" :pick="pickFolder" @browse="mode = 'browse'" />
		<div v-else-if="mode === 'browse'">
			<NcButton variant="tertiary" @click="mode = 'documents'">{{ t('filing', 'Back to Documents') }}</NcButton>
			<Browse :initial="browsePath || folder" :pick="pickFolder" @opened="browsePath = $event" />
		</div>
		<template v-else-if="mode === 'history'">
			<h2>{{ t('filing', 'Filing history') }}</h2>
			<p role="status">{{ message }}</p>
			<p v-if="!entries.length">{{ t('filing', 'Moves and renames you approve will appear here.') }}</p>
			<article v-for="entry in entries" :key="entry.id" class="event">
				<Icon :path="Number(entry.reverses) ? mdiUndo : mdiFileDocumentOutline" />
				<div>
					<b>{{ eventLabel(entry) }}</b>
					<small>{{ new Date(Number(entry.created_at) * 1000).toLocaleString() }}</small>
					<div>/{{ entry.source_path }} → /{{ entry.target_path }}</div>
				</div>
				<NcButton variant="tertiary" :aria-label="t('filing', 'Undo')" :title="t('filing', 'Undo')" v-if="entry.phase === 'done' && !Number(entry.reverses) && latest.get(String(entry.file_id))?.id === entry.id" :disabled="working" @click="reverse(entry)"><template #icon><Icon :path="mdiUndo" /></template></NcButton>
			</article>
			<NcButton v-if="more" :disabled="working" @click="loadHistory(true)">{{ t('filing', 'Show older changes') }}</NcButton>
		</template>
		<template v-else-if="selected">
			<div class="bar filing-pager">
				<NcButton variant="tertiary" :aria-label="t('filing', 'Back to list')" :title="t('filing', 'Back to list')" :disabled="working" @click="review(-1)"><template #icon><Icon :path="mdiArrowLeft" /></template></NcButton>
				<span>{{ t('filing', 'Document {index} of {total}', { index: index + 1, total: rows.length }) }}</span>
				<NcButton variant="tertiary" :aria-label="t('filing', 'Previous')" :title="t('filing', 'Previous')" :disabled="working || index === 0" @click="review(index - 1)"><template #icon><Icon :path="mdiChevronLeft" /></template></NcButton>
				<NcButton variant="tertiary" :aria-label="t('filing', 'Next')" :title="t('filing', 'Next')" :disabled="working || index + 1 >= rows.length" @click="review(index + 1)"><template #icon><Icon :path="mdiChevronRight" /></template></NcButton>
			</div>
			<div class="review">
				<DocumentPreview :key="selected.current + selected.etag"
					:path="fullPath" :name="selected.basename" :id="selected.id" :etag="selected.etag" />
				<div class="details">
					<h2>{{ t('filing', 'Review changes') }}</h2>
					<h3>{{ t('filing', 'Current name') }}</h3>
					<p>{{ selected.basename }}</p>
					<NcTextField v-model="selected.suggested" :disabled="working" :label="t('filing', 'New name')" @update:model-value="selected.conflict = false; selected.touched = true" />
					<p v-if="selected.ai && !selected.touched">{{ t('filing', 'Suggested by AI. Check it before you apply it.') }}</p>
					<strong v-if="!moving && selected.conflict">{{ t('filing', 'Name conflict') }}</strong>
					<strong v-else-if="!validName(selected.basename, selected.suggested)">{{ t('filing', 'Use a valid name and keep the original extension.') }}</strong>
					<h3>{{ t('filing', 'Current folder') }}</h3>
					<p>{{ fullPath.slice(0, -selected.basename.length) }}</p>
					<h3>{{ t('filing', 'Destination') }}</h3>
					<p>{{ destination }}</p>
					<p v-if="!selected.filed && !selected.destination" role="status">{{ locating ? t('filing', 'Looking for a matching folder…') : reason }}</p>
					<div class="bar">
						<NcButton :disabled="working" @click="chooseDestination">{{ t('filing', 'Change folder') }}</NcButton>
						<NcButton variant="tertiary" v-if="moving" :disabled="working" @click="selected.destination = parent(selected)">{{ t('filing', 'Keep here') }}</NcButton>
					</div>
					<NcButton variant="tertiary" v-if="currentWatch && parent(selected) === folder" :disabled="working" @click="configure(currentWatch, selected)">
						{{ t('filing', 'Create rule from this document') }}
					</NcButton>
					<p v-if="selected.category">{{ t('filing', 'Type: {type}', { type: categories[selected.category] ?? selected.category }) }}</p>
					<p v-if="hasText">{{ hasOcr ? t('filing', 'Classify sends this document to your configured OCR and AI providers.') : t('filing', 'Classify sends only the file name to your configured AI provider.') }}</p>
					<div class="bar">
						<NcButton v-if="hasText" :disabled="working" @click="analyse(selected)">{{ t('filing', 'Classify') }}</NcButton>
						<NcButton variant="primary" :disabled="working || locating || (!moving && (selected.conflict || selected.basename === selected.suggested)) || !validName(selected.basename, selected.suggested)" @click="change(selected, selected.suggested, false, destination)">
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
		<Simulation v-else-if="mode === 'rules' && simulation" :inbox="simulation" @busy="working = $event" @close="simulation = undefined" @filed="markFiled" />
		<Rules v-else-if="mode === 'rules'" v-model:watches="watches" v-model:editing="editing" v-model:working="working" v-model:error="serviceError"
			:folder="folder" :rows="rows" :has-text="hasText" :pick="pickFolder" @simulate="simulation = $event" />
		<template v-else>
			<div class="bar">
				<h2>{{ t('filing', 'Inbox') }}</h2>
				<NcButton variant="primary" :disabled="busy || working" @click="choose">
					<template #icon><Icon :path="mdiFolderOpenOutline" /></template>
					{{ t('filing', 'Choose folder') }}
				</NcButton>
			</div>
			<div v-if="watches.length" class="watches">
				<h3>{{ t('filing', 'Watched inboxes') }}</h3>
				<div v-for="watch in watches" :key="watch.id" class="event">
					<Icon :path="mdiFolderOpenOutline" />
					<div>
						<b>{{ watch.path || t('filing', 'Folder unavailable') }}</b>
						<small v-if="watch.mailFailure === 'failed'" role="alert">{{ t('filing', 'Mail import failed. Open Import from Mail to retry.') }}</small>
						<small v-else-if="watch.mailFailure" role="status">{{ t('filing', 'Mail import failed. Nextcloud will retry automatically.') }}</small>
						<small v-else-if="watch.mailUnavailable" role="alert">{{ t('filing', 'Mail integration unavailable. Check that Mail is enabled and compatible.') }}</small>
						<small v-else>{{ watch.changed ? t('filing', 'Changes detected') : t('filing', 'Watching for new files') }}</small>
						<small v-if="watch.mailSkipped.length" role="status">{{ t('filing', 'Some Mail attachments were skipped. Open Import from Mail for details.') }}</small>
						<small v-if="watch.ai" role="status">{{ aiStatus(watch) }}</small>
					</div>
					<NcButton v-if="watch.path && watch.path !== folder" :disabled="busy || working" @click="openWatch(watch.path)">{{ t('filing', 'Open') }}</NcButton>
					<NcActions :aria-label="t('filing', 'Inbox actions')">
						<NcActionButton v-if="watch.path || watch.mailFailure || watch.mailUnavailable || watch.mailSkipped.length" :disabled="working" close-after-click @click="mailWatch = watch">{{ t('filing', 'Import from Mail') }}</NcActionButton>
						<NcActionButton v-if="watch.path" :disabled="working" @click="configure(watch)">{{ t('filing', 'Add rule') }}</NcActionButton>
						<NcActionButton :disabled="busy || working" @click="toggleWatch(watch.id)">{{ t('filing', 'Stop watching') }}</NcActionButton>
					</NcActions>
				</div>
			</div>
			<MailImport v-if="mailWatch" :key="mailWatch.id" :watch="watches.find(w => w.id === mailWatch.id) ?? mailWatch" @close="mailWatch = null; refreshWatches()" />
			<p v-if="serviceError"  role="alert">{{ serviceError }}</p>
			<template v-if="folder">
				<div class="bar">
					<h3>{{ folder }}</h3>
					<NcButton v-if="!currentWatch" :disabled="busy || working || failed" @click="toggleWatch()">{{ t('filing', 'Watch folder') }}</NcButton>
					<NcCheckboxRadioSwitch v-model="recursive" :disabled="busy || working" @update:model-value="restart">
						{{ t('filing', 'Include subfolders') }}
					</NcCheckboxRadioSwitch>
					<NcButton v-if="busy" @click="stop = true">{{ t('filing', 'Stop scan') }}</NcButton>
					<NcButton v-else-if="iterator" @click="readBatch">{{ t('filing', 'Continue scan') }}</NcButton>
				</div>
				<div v-if="currentWatch" class="ai">
					<NcCheckboxRadioSwitch type="switch" :model-value="!!currentWatch.ai" :disabled="working || (!currentWatch.ai && !canClassify)" aria-describedby="filing-ai-hint" @update:model-value="toggleAi">
						{{ t('filing', 'Suggest type and name of new files with AI') }}
					</NcCheckboxRadioSwitch>
					<p id="filing-ai-hint">{{ aiHint }}</p>
					<NcButton v-if="currentWatch.ai && classifiable.length && !busy && !iterator && !failed" :disabled="working || !canClassify" @click="confirming = true">{{ t('filing', 'Classify existing files') }}</NcButton>
				</div>
				<NcDialog v-if="confirming" :name="t('filing', 'Classify existing files')" :message="confirmation" :buttons="[
					{ label: t('filing', 'Cancel'), callback: () => { confirming = false } },
					{ label: t('filing', 'Send'), variant: 'primary', callback: classifyExisting },
				]" @closing="confirming = false" />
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
								<small v-if="row.ai && !row.touched">{{ t('filing', 'Suggested by AI') }}</small>
								<strong v-if="row.conflict">{{ t('filing', 'Name conflict') }}</strong>
							</td>
							<td><NcButton variant="tertiary" :aria-label="t('filing', 'Review')" :title="t('filing', 'Review')" :disabled="busy || working" @click="review(rows.indexOf(row))"><template #icon><Icon :path="mdiChevronRight" /></template></NcButton></td>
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
		</NcAppContent>
	</NcContent>
</template>

<script setup lang="ts">
import NcContent from '@nextcloud/vue/components/NcContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { emit } from '@nextcloud/event-bus'
import { api } from './api'
import { historyRow, latestByFile, isFiled, mergeRows } from './activity.js'
import { parent } from './destinations.js'
import Icon from './Icon.vue'
import Rules, { type Rule } from './Rules.vue'
import Simulation from './Simulation.vue'
import MailImport from './MailImport.vue'
const mailWatch = ref(null)
import Documents from './Documents.vue'
import Browse from './Browse.vue'
import SavedFilters from './SavedFilters.vue'
import { documentLink, filterLink, parseLink, saved } from './savedFilters.js'
import { mdiTune, mdiArrowLeft, mdiChevronLeft, mdiChevronRight, mdiHistory, mdiUndo, mdiInboxOutline, mdiFolderOpenOutline, mdiFileDocumentOutline, mdiClipboardCheckOutline } from '@mdi/js'
import DocumentPreview from './DocumentPreview.vue'
import { onBeforeUnmount, computed, ref, shallowRef, onMounted, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import { FilePickerClosed, getFilePickerBuilder } from '@nextcloud/dialogs'
import '@nextcloud/dialogs/style.css'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { scan, folderPath } from './scan.js'

import NcTextField from '@nextcloud/vue/components/NcTextField'
import { applyProposals, classify, metadata, ocr, rename, sameRevision, text, validName } from './filing.js'
import { request, run } from './tasks'

type Row = { filed?: boolean, destination?: string, current: string, basename: string, suggested: string, conflict: boolean, category?: string, id: string, etag: string,
	/** State of the background classification, whether it set the name, and whether the user changed that. */
	state?: string, ai?: boolean, touched?: boolean }
type Place = { path: string | null, reason: 'sender' | 'name' | 'here' | 'tie' | 'none' | 'library', sender?: string, amount?: number, total?: number, words?: string[] }
type Entry = { phase: string, automatic: number, id: number, file_id: number, source_path: string, target_path: string, revision: string, reverses: number, created_at: number }
type Watch = { mailSkipped: { name: string, reason: 'size' | 'type' }[], mailFailure: 'failed' | 'retrying' | null, mailUnavailable: boolean, rules: Rule[], id: number, path: string, etag: string, changed: boolean,
	/** Number of files per state, or null if the folder did not opt in. */
	ai: Record<string, number> | null, aiLimit: { daily: number, exhausted: boolean } }
function eventLabel(entry: Entry) {
	if (entry.phase === 'pending') return t('filing', 'Awaiting verification')
	if (entry.phase !== 'done') return t('filing', 'Unverified — check Files')
	if (Number(entry.reverses)) return t('filing', 'Undone')
	return Number(entry.automatic) ? t('filing', 'Filed automatically') : t('filing', 'Filed')
}

const simulation = ref<Watch>()
function markFiled(id: string) {
	const row = rows.value.find(row => row.id === id)
	if (row) row.filed = true
	scannedRevision = ''
}
const editing = ref<{ watch: Watch, row?: Row, destination?: string }>()

function configure(watch: Watch, row?: Row) {
	editing.value = { watch, row, destination: row && moving.value ? destination.value : '' }
	mode.value = 'rules'
}

const categories: Record<string, string> = {
	invoice: t('filing', 'Invoice'), receipt: t('filing', 'Receipt'), contract: t('filing', 'Contract'),
	insurance: t('filing', 'Insurance'), letter: t('filing', 'Letter'), other: t('filing', 'Other'),
}
const confirming = ref(false)
const canClassify = computed(() => hasText.value && Boolean(currentWatch.value?.aiLimit.daily))
const aiHint = computed(() => {
	if (!currentWatch.value?.aiLimit.daily) return t('filing', 'Your administrator has switched this off.')
	if (!hasText.value) return t('filing', 'Needs an AI provider for text. Ask your administrator to set one up.')
	return t('filing', 'Sends the text of new files to the AI provider set up by your administrator, except files moved by a rule. You check every suggestion in Review.')
})
// Only files directly in the watched folder that were not sent yet.
const inFolder = computed(() => rows.value.filter(row => !row.filed && parent(row) === folder.value))
const classifiable = computed(() => inFolder.value.filter(row => (!row.state || row.state === 'failed') && !row.category).slice(0, 500))
const confirmation = computed(() => {
	const count = classifiable.value.length
	const daily = currentWatch.value?.aiLimit.daily ?? 0
	return n('filing', 'Send the text of %n file to your AI provider?', 'Send the text of %n files to your AI provider?', count)
		+ (count > daily ? ' ' + t('filing', 'At {daily} a day this takes {days} days.', { daily, days: Math.ceil(count / daily) }) : '')
})

function aiStatus({ ai, aiLimit }: Watch) {
	const { queued = 0, running = 0, failed = 0, unreadable = 0 } = ai ?? {}
	const parts = [
		queued + running && n('filing', '%n file waiting', '%n files waiting', queued + running),
		failed && n('filing', '%n file failed', '%n files failed', failed),
		unreadable && n('filing', '%n file without readable text', '%n files without readable text', unreadable),
	].filter(Boolean)
	return t('filing', 'AI suggestions on') + (parts.length ? ': ' + parts.join(', ') : '')
		+ (queued && aiLimit.exhausted ? '. ' + t('filing', 'Daily limit reached, continues tomorrow') : '')
}

async function toggleAi(enabled: boolean) {
	const id = currentWatch.value?.id
	working.value = true
	try {
		await api('classification', { id, enabled })
		if (!enabled) rows.value.forEach(row => { row.state = undefined })
		watches.value = await api('watches')
		serviceError.value = ''
	} catch {
		serviceError.value = t('filing', 'Could not change the AI suggestions. Try again.')
	} finally {
		working.value = false
	}
}

async function classifyExisting() {
	confirming.value = false
	working.value = true
	try {
		await api('classification/queue', { id: currentWatch.value?.id, files: classifiable.value.map(row => Number(row.id)) })
		watches.value = await api('watches')
		await loadProposals()
		serviceError.value = ''
	} catch {
		serviceError.value = t('filing', 'Could not queue the files. Try again.')
	} finally {
		working.value = false
	}
}

/** Adds stored suggestions to the scanned rows. The open document keeps what the user sees. */
async function loadProposals() {
	if (!currentWatch.value?.ai) return
	const loaded = JSON.stringify(currentWatch.value.ai)
	let waiting = false
	const files = inFolder.value.map(row => Number(row.id))
	for (let offset = 0; offset < files.length; offset += 500) {
		const proposals = await api('proposals', { files: files.slice(offset, offset + 500) })
		waiting = applyProposals(rows.value, proposals, selected.value) || waiting
	}
	known = loaded
	postponed = waiting
}
let known = ''
// A suggestion arrived for the open document. It is added when the user leaves it.
let postponed = false

const entries = ref<Entry[]>([])
const more = ref(false)
const watches = ref<Watch[]>([])
const currentWatch = computed(() => watches.value.find(item => item.path === folder.value))
const latest = computed(() => latestByFile(entries.value.filter(entry => entry.phase === 'done')))
const serviceError = ref('')
let timer: ReturnType<typeof setInterval>
let refreshing = false
let scannedRevision = ''

async function loadHistory(append = false) {
	try {
		if (!append) await api('recover', {})
		const page = await api(append ? 'history?before=' + entries.value.at(-1)?.id : 'history')
		entries.value = append ? [...entries.value, ...page] : page
		more.value = page.length === 50
	} catch {
		message.value = t('filing', 'Could not load history.')
	}
}

async function reverse(entry: Entry) {
	const snapshot = historyRow(entry)
	const original = entry.source_path.split('/').pop()!
	const row = rows.value.find(item => item.id === snapshot.id && item.current === snapshot.current && item.etag === snapshot.etag)
		?? { ...snapshot, suggested: snapshot.basename, conflict: false }
	await change(row, original, true, parent({ current: entry.source_path, basename: original }), Number(entry.id))
}

async function openWatch(path: string) {
	history.replaceState(null, '', '#' + encodeURIComponent(path))
	recursive.value = false
	await start(path, false)
}

async function toggleWatch(removeId?: number) {
	working.value = true
	try {
		const id = removeId ?? Number((await getClient().stat(getRootPath() + folder.value, metadata)).data.props.fileid)
		editing.value = undefined
		await api('watch', { id, action: removeId ? 'remove' : 'add' })
		watches.value = await api('watches')
		serviceError.value = ''
	} catch {
		serviceError.value = t('filing', 'Could not update monitored folders. Check folder access and try again.')
	} finally {
		working.value = false
	}
}

async function refreshWatches() {
	if (editing.value || refreshing || busy.value || working.value || document.hidden) return
	refreshing = true
	try {
		watches.value = await api('watches')
		serviceError.value = ''
		const watch = currentWatch.value
		if (watch?.ai && JSON.stringify(watch.ai) !== known) await loadProposals()
		if (!watch || watch.etag === scannedRevision || mode.value !== 'inbox' || busy.value || working.value || iterator.value) return
		const old = rows.value
		const undo = last.value
		await start(watch.path, recursive.value)
		rows.value = mergeRows(old, rows.value)
		await loadProposals()
		last.value = undo
	} catch {
		serviceError.value = t('filing', 'Could not refresh watched folders.')
	} finally {
		refreshing = false
	}
}
onBeforeUnmount(() => {
	clearInterval(timer)
	window.removeEventListener('hashchange', followLink)
})

const working = ref(false)
const message = ref('')
const last = ref<{ row: Row, original: string, folder: string, moved: boolean, eventId: number }>()
const hasText = ref(false)
const hasOcr = ref(false)
const root = () => getRootPath() + '/'

async function change(row: Row, name: string, undo = false, target = parent(row), reverseId = 0) {
	if (working.value || busy.value) return
	working.value = true
	message.value = ''
	try {
		const original = row.basename
		const previous = parent(row)
		const source = row.current
		if (undo && !reverseId && last.value) {
			target = last.value.folder
			reverseId = last.value.eventId
		}
		const moved = previous !== target
		let eventId = 0
		const updated = await rename(getClient(), root(), row, name, target, async (current: string) => {
			const record = await api('prepare', { fileId: Number(row.id), source, target: current, revision: row.etag, reverses: reverseId })
			eventId = record.id
		})
		Object.assign(row, updated, { destination: target, filed: !undo })
		browsePath.value = target
		last.value = undefined
		try {
			await api('finish', { id: eventId })
			if (!undo) last.value = { row, original, folder: previous, moved, eventId }
			await loadHistory()
		} catch {
			message.value = t('filing', 'The file changed. Open History to verify the result.')
			return
		}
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
		Object.assign(row, suggestion, { conflict: false, ai: true, touched: false })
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
	{ id: 'documents', title: t('filing', 'Documents'), icon: mdiFolderOpenOutline },
	{ id: 'rules', title: t('filing', 'Rules'), icon: mdiTune },
	{ id: 'history', title: t('filing', 'History'), icon: mdiHistory },
]
// The filter or document a link asks for, and what Documents shows right now.
const target = ref<{ filter?: string, document?: number }>(parseLink(location.hash) ?? {})
const active = ref<string>()
const opened = ref<number>()
const ready = ref(false)
const mode = ref(parseLink(location.hash) ? 'documents' : 'inbox')
watch(mode, () => { if (mode.value !== 'documents') active.value = opened.value = undefined })
watch([active, opened], () => {
	const link = active.value ? filterLink(active.value) : opened.value ? documentLink(opened.value) : folder.value && '#' + encodeURIComponent(folder.value)
	history.replaceState(null, '', link || location.pathname + location.search)
})
async function loadFilters() {
	// Documents work without the saved filters.
	saved.value = await api('filters').catch(() => saved.value)
	ready.value = true
}
function showDocuments(link: { filter?: string, document?: number }) {
	if (isMobile.value) emit('toggle-navigation', { open: false })
	simulation.value = editing.value = undefined
	target.value = link
	mode.value = 'documents'
}
/** Unified Search opens its results by changing the hash if Filing is already open. */
async function followLink() {
	const link = parseLink(location.hash)
	if (!link) return
	if (link.filter && !saved.value.some(filter => filter.id === link.filter)) await loadFilters()
	showDocuments(link)
}
const browsePath = ref('')
const isMobile = useIsMobile()
function navigate(tab: string) {
	if (busy.value || working.value || (tab === 'review' && !rows.value.length)) return
	simulation.value = undefined
	if (mode.value === 'rules') {
		editing.value = undefined
		serviceError.value = ''
	}
	if (isMobile.value) emit('toggle-navigation', { open: false })
	if (tab === 'documents') {
		showDocuments({})
	} else if (tab === 'review') {
		review(index.value >= 0 ? index.value : Math.max(0, rows.value.findIndex(row => !row.filed)))
	} else {
		mode.value = tab
		if (tab === 'history') loadHistory()
	}
}
const index = ref(-1)
const selected = computed(() => mode.value === 'review' ? rows.value[index.value] : undefined)
const fullPath = computed(() => '/' + selected.value.current)
const folders = new Set<string>()
const seen = new Set<string>()
watch(selected, () => { if (postponed) loadProposals().catch(() => {}) })
const place = ref<Place>()
const locating = ref(false)
let lookup = 0
const destination = computed(() => selected.value.destination ?? (selected.value.filed ? undefined : place.value?.path) ?? parent(selected.value))
const reason = computed(() => {
	const { reason, sender, amount, total, words } = place.value ?? {}
	switch (reason) {
	case 'sender': return sender
		? t('filing', '{amount} of {total} documents from {sender} are here', { amount: amount!, total: total!, sender })
		: t('filing', '{amount} of {total} documents from similar senders are here', { amount: amount!, total: total! })
	case 'name': return t('filing', 'The folder name matches: {words}', { words: words!.map(word => categories[word] ?? word).join(', ') })
	case 'here': return t('filing', 'Similar documents are already here.')
	case 'tie': return t('filing', 'Several folders fit. Pick one with Change folder.')
	case 'library': return t('filing', 'Add your archive folders in Documents to get folder suggestions.')
	case 'none': return t('filing', 'No matching folder found.')
	}
	return ''
})
// Not while typing a name, so the destination does not change under the pointer.
watch(() => selected.value && !selected.value.filed ? [selected.value.id, selected.value.etag, selected.value.category].join('/') : '', async key => {
	const current = ++lookup
	const row = selected.value
	place.value = undefined
	locating.value = Boolean(key)
	if (!key || !row) return
	const found = await api('destination', { file: Number(row.id), name: row.suggested, category: row.category ?? '', folders: [...folders].slice(0, 500) }).catch(() => undefined)
	if (current !== lookup) return
	place.value = found
	locating.value = false
})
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
	const watch = currentWatch.value
	scannedRevision = watch?.etag ?? ''
	await readBatch()
	if (failed.value) scannedRevision = ''
	if (watch?.changed && !failed.value && !iterator.value && !skipped.value) {
		await api('watch', { action: 'seen', id: watch.id, etag: watch.etag })
			.then(() => { watch.changed = false })
			.catch(() => { scannedRevision = '' })
	}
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
			const batch = result.value.rows
			const records = []
			for (let offset = 0; offset < batch.length; offset += 250) {
				const ids = batch.slice(offset, offset + 250).map(row => row.id)
				records.push(...await api('latest', { ids }))
			}
			const revisions = latestByFile(records)
			for (const row of batch) {
				const current = (folder.value === '/' ? '' : folder.value.slice(1) + '/') + row.current
				if (!seen.has(row.id)) rows.value.push({ ...row, current, filed: isFiled({ ...row, current }, revisions) })
				seen.add(row.id)
			}
		}
		// Reviewing works without the suggestions.
		await loadProposals().catch(() => {})
	} catch {
		failed.value = true
		iterator.value = undefined
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	window.addEventListener('hashchange', followLink)
	loadFilters()
	request('tasktypes').then(({ types }) => {
		hasText.value = Boolean(types[text])
		hasOcr.value = Boolean(types[ocr])
	}).catch(() => { hasText.value = false })
	await Promise.all([loadHistory(), refreshWatches()])
	timer = setInterval(refreshWatches, 15000)
	const linked = parseLink(location.hash)
	if (!location.hash || linked) {
		const first = watches.value.find(item => item.path)
		if (first && !folder.value) await (linked ? start(first.path, false) : openWatch(first.path))
		return
	}
	try {
		await start(decodeURIComponent(location.hash.slice(1)), false)
	} catch {
		failed.value = true
	}
})
</script>

<style scoped>
.event { display: flex; align-items: center; flex-wrap: wrap; gap: 12px; padding: 16px 0; border-bottom: 1px solid var(--color-border); }
.event > div:first-of-type { flex: 1; min-width: 140px; }
.event svg { color: var(--color-primary-element); }
.watches h3 { font-size: 16px; margin-bottom: 0; }
.watches { margin-bottom: 20px; }
:global(#filing) { display: contents; }
[inert] { opacity: .5; }
.bar h2, .bar h3 { margin: 0 auto 0 0; }
.filename { display: flex; gap: 10px; align-items: center; font-weight: 600; }
.details h2 { margin-top: 0; }
.filename svg { color: var(--color-primary-element); flex-shrink: 0; }
small, strong { display: block; font-size: 13px; font-weight: normal; color: var(--color-text-maxcontrast); }
th:last-child { width: 68px; }
td { height: 75px; }
@media (max-width: 600px) {
	td:nth-child(2), th:nth-child(2) { display: none; }
}

.filing { width: 100%; max-width: 1220px; min-width: 0; margin-inline: auto; padding: 48px 24px 24px; overflow-wrap: anywhere; }
p, h3 { margin: 16px 0; }
table { width: 100%; table-layout: fixed; }
th, td { padding: 12px; text-align: start; white-space: normal; border-bottom: 1px solid var(--color-border); }
strong { display: block; color: var(--color-text-error); }
.review { display: grid; grid-template-columns: minmax(0, 1.65fr) minmax(300px, 1fr); gap: 24px; }
.bar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
.filing-pager { gap: 4px; }
.filing-pager > span { margin-inline-start: auto; }
.details > .bar { margin-block: 12px; }
td:last-child > * { margin-inline-start: auto; }
.details h3 { font-size: 15px; font-weight: bold; margin-bottom: 4px; }
.details p { margin-top: 4px; }
@media (max-width: 740px) {
	.review { grid-template-columns: minmax(0, 1fr); gap: 12px; }
	.filing { padding: 12px; }
}
@media (max-width: 1023px) {
	.filing { padding-top: 52px; }
}
</style>
