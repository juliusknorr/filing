<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="Filing">
		<NcAppNavigation>
			<template #list>
				<NcAppNavigationItem v-for="tab in tabs" :key="tab.id" :name="tab.title"
					:active="!active && (mode === tab.id || (mode === 'rules' && origin === tab.id))" :allow-collapse="tab.id === 'documents'" open :inert="working"
					@click.prevent="navigate(tab.id)">
					<template #icon><Icon :path="tab.icon" /></template>
					<template v-if="tab.id === 'inbox' && waiting" #counter>
						<NcCounterBubble :count="waiting" :active="mode === tab.id" />
					</template>
					<template v-if="tab.id === 'documents' && saved.length" #default>
						<SavedFilters :active="active" @open="showDocuments" />
					</template>
				</NcAppNavigationItem>
			</template>
			<template #footer>
				<ul class="footer">
					<NcAppNavigationItem :name="t('filing', 'Settings')" :active="mode === 'settings' || (mode === 'rules' && origin === 'settings')" :inert="working" @click.prevent="navigate('settings')">
						<template #icon><Icon :path="mdiCogOutline" /></template>
					</NcAppNavigationItem>
				</ul>
			</template>
		</NcAppNavigation>
		<NcAppContent>
		<section class="filing">
			<Inbox v-if="loaded" v-show="mode === 'inbox'" v-model:working="working" v-model:total="waiting" :watches="watches" :path="folder" :visible="mode === 'inbox'"
				:has-text="hasText" :has-ocr="hasOcr" :pick="pickFolder" @rule="createRule" @watch="addWatch" @settings="navigate('settings')" @leave="openFolder('')" />
			<p v-if="mode === 'inbox' && serviceError" role="alert">{{ serviceError }}</p>
			<Documents v-if="mode === 'documents' && ready" v-model:active="active" v-model:opened="opened" :target="target" @settings="navigate('settings')" />
			<Settings v-else-if="mode === 'settings'" v-model:watches="watches" v-model:working="working" v-model:error="serviceError" :has-text="hasText" :pick="pickFolder"
				@rules="openRules" @watch="addWatch" />
			<Simulation v-else-if="mode === 'rules' && ruleWatch && testing" :inbox="ruleWatch" @busy="working = $event" @close="testing = false" />
			<Rules v-else-if="mode === 'rules' && ruleWatch" :key="ruleWatch.id" v-model:watches="watches" v-model:editing="editing" v-model:working="working" v-model:error="serviceError"
				:watch="ruleWatch" :has-text="hasText" :pick="pickFolder" @simulate="testing = true" @close="navigate('settings')" />
			<template v-else-if="mode === 'history'">
				<h2>{{ t('filing', 'History') }}</h2>
				<p role="status">{{ message }}</p>
				<p v-if="!entries.length">{{ t('filing', 'Filed documents appear here.') }}</p>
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
		</section>
		</NcAppContent>
	</NcContent>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { emit } from '@nextcloud/event-bus'
import { FilePickerClosed, getFilePickerBuilder } from '@nextcloud/dialogs'
import '@nextcloud/dialogs/style.css'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import { mdiCogOutline, mdiFileDocumentOutline, mdiFolderOpenOutline, mdiHistory, mdiInboxOutline, mdiUndo } from '@mdi/js'
import Documents from './Documents.vue'
import Icon from './Icon.vue'
import Inbox, { type Row } from './Inbox.vue'
import Rules, { type Editing } from './Rules.vue'
import SavedFilters from './SavedFilters.vue'
import Settings, { type Watch } from './Settings.vue'
import Simulation from './Simulation.vue'
import { historyRow, latestByFile } from './activity.js'
import { api } from './api'
import { folderPath, parent } from './destinations.js'
import { metadata, ocr, text } from './filing.js'
import { move, problem } from './move'
import { documentLink, filterLink, parseLink, saved } from './savedFilters.js'
import { request } from './tasks'

type Entry = { phase: string, automatic: number, id: number, file_id: number, source_path: string, target_path: string, revision: string, reverses: number, created_at: number }

const tabs = [
	{ id: 'inbox', title: t('filing', 'Inbox'), icon: mdiInboxOutline },
	{ id: 'documents', title: t('filing', 'Documents'), icon: mdiFolderOpenOutline },
	{ id: 'history', title: t('filing', 'History'), icon: mdiHistory },
]
const mode = ref(parseLink(location.hash) ? 'documents' : 'inbox')
const working = ref(false)
const waiting = ref(0)
const serviceError = ref('')
const hasText = ref(false)
const hasOcr = ref(false)
const isMobile = useIsMobile()

function navigate(tab: string) {
	if (working.value) return
	if (isMobile.value) emit('toggle-navigation', { open: false })
	editing.value = undefined
	testing.value = false
	serviceError.value = message.value = ''
	if (tab === 'documents') {
		showDocuments({})
		return
	}
	// The Inbox entry leads back from a single folder to all of them.
	if (tab === 'inbox' && mode.value === 'inbox') openFolder('')
	mode.value = tab
	if (tab === 'history') loadHistory()
}

// A folder opened from the menu in Files, or empty for all watched folders.
const folder = ref('')
function openFolder(path: string) {
	folder.value = path
	mode.value = 'inbox'
	updateLink()
}
function linkedFolder() {
	try {
		const path = decodeURIComponent(location.hash.slice(1))
		return path.startsWith('/') ? folderPath(path) : ''
	} catch {
		return ''
	}
}

// The filter or document a link asks for, and what Documents shows right now.
const target = ref<{ filter?: string, document?: number }>(parseLink(location.hash) ?? {})
const active = ref<string>()
const opened = ref<number>()
const ready = ref(false)
function updateLink() {
	const link = active.value ? filterLink(active.value) : opened.value ? documentLink(opened.value) : folder.value && '#' + encodeURIComponent(folder.value)
	history.replaceState(null, '', link || location.pathname + location.search)
}
watch(mode, () => { if (mode.value !== 'documents') active.value = opened.value = undefined })
watch([active, opened], updateLink)
async function loadFilters() {
	// Documents work without the saved filters.
	saved.value = await api('filters').catch(() => saved.value)
	ready.value = true
}
function showDocuments(link: { filter?: string, document?: number }) {
	if (isMobile.value) emit('toggle-navigation', { open: false })
	editing.value = undefined
	testing.value = false
	target.value = link
	mode.value = 'documents'
}
/** Unified Search opens its results by changing the hash if Filing is already open. */
async function followLink() {
	const link = parseLink(location.hash)
	if (link) {
		if (link.filter && !saved.value.some(filter => filter.id === link.filter)) await loadFilters()
		showDocuments(link)
	} else if (linkedFolder() && !working.value) {
		openFolder(linkedFolder())
	}
}

const watches = ref<Watch[]>([])
const loaded = ref(false)
let timer: ReturnType<typeof setInterval>
let refreshing = false
async function refreshWatches() {
	if (editing.value || refreshing || working.value || document.hidden) return
	refreshing = true
	try {
		const found = await api('watches')
		// A change made meanwhile is newer than this answer.
		if (!working.value) watches.value = found
		if (mode.value === 'inbox') serviceError.value = ''
	} catch {
		serviceError.value = t('filing', 'Could not refresh watched folders.')
	} finally {
		refreshing = false
	}
}
async function addWatch(path?: string) {
	try {
		path ??= folderPath(await pickFolder())
	} catch (error) {
		if (!(error instanceof FilePickerClosed)) serviceError.value = t('filing', 'Could not open folder.')
		return
	}
	working.value = true
	try {
		await api('watch', { id: Number((await getClient().stat(getRootPath() + path, metadata)).data.props.fileid), action: 'add' })
		watches.value = await api('watches')
		serviceError.value = ''
	} catch {
		serviceError.value = t('filing', 'Could not watch this folder. Check your access. Up to 20 folders can be watched.')
	} finally {
		working.value = false
	}
}

// Rules belong to one watched folder. They open from Settings, or for a document from the Inbox.
const ruleId = ref(0)
const ruleWatch = computed(() => watches.value.find(({ id }) => id === ruleId.value))
const origin = ref('settings')
const editing = ref<Editing>()
const testing = ref(false)
function openRules({ id }: Watch) {
	serviceError.value = ''
	ruleId.value = id
	origin.value = 'settings'
	mode.value = 'rules'
}
function createRule(watch: Watch, row: Row, destination: string) {
	openRules(watch)
	origin.value = 'inbox'
	editing.value = { row, destination }
}
watch(editing, () => { if (!editing.value && mode.value === 'rules' && origin.value === 'inbox') mode.value = 'inbox' })
watch(ruleWatch, () => { if (!ruleWatch.value && mode.value === 'rules') navigate('settings') })

const entries = ref<Entry[]>([])
const more = ref(false)
const message = ref('')
const latest = computed(() => latestByFile(entries.value.filter(entry => entry.phase === 'done')))
function eventLabel(entry: Entry) {
	if (entry.phase === 'pending') return t('filing', 'Awaiting verification')
	if (entry.phase !== 'done') return t('filing', 'Unverified, check it in Files')
	if (Number(entry.reverses)) return t('filing', 'Undone')
	return Number(entry.automatic) ? t('filing', 'Filed automatically') : t('filing', 'Filed')
}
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
	working.value = true
	message.value = ''
	try {
		const basename = entry.source_path.split('/').pop()!
		const { row, verified } = await move(historyRow(entry), basename, parent({ current: entry.source_path, basename }), Number(entry.id))
		message.value = verified ? t('filing', 'Moved back to {path}', { path: '/' + row.current }, undefined, { escape: false, sanitize: false }) : t('filing', 'The file changed meanwhile. Check it in Files.')
	} catch (error) {
		message.value = problem(error)
	} finally {
		working.value = false
	}
	await loadHistory()
}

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

onMounted(async () => {
	window.addEventListener('hashchange', followLink)
	folder.value = linkedFolder()
	loadFilters()
	request('tasktypes').then(({ types }) => {
		hasText.value = Boolean(types[text])
		hasOcr.value = Boolean(types[ocr])
	}).catch(() => { hasText.value = false })
	// Finishes moves whose confirmation got lost, so they are not listed again.
	await Promise.all([api('recover', {}).catch(() => {}), refreshWatches()])
	loaded.value = true
	timer = setInterval(refreshWatches, 15000)
})
onBeforeUnmount(() => {
	clearInterval(timer)
	window.removeEventListener('hashchange', followLink)
})
</script>

<style scoped>
:global(#filing) { display: contents; }
[inert] { opacity: .5; }
.footer { padding: var(--app-navigation-padding, 4px); }
.filing { width: 100%; max-width: 1220px; min-width: 0; margin-inline: auto; padding: 48px 24px 24px; overflow-wrap: anywhere; }
.filing :deep(h2) { margin-top: 0; }
.event { display: flex; align-items: center; flex-wrap: wrap; gap: 12px; padding: 16px 0; border-bottom: 1px solid var(--color-border); }
.event > div:first-of-type { flex: 1; min-width: 140px; }
.event svg { color: var(--color-primary-element); }
small { display: block; font-size: 13px; color: var(--color-text-maxcontrast); }
p { margin: 16px 0; }
@media (max-width: 1023px) {
	.filing { padding: 52px 12px 12px; }
}
</style>
