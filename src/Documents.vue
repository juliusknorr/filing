<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="toolbar heading">
		<h2>{{ t('filing', 'Documents') }}</h2>
		<template v-if="count">
			<NcButton v-for="view in views" :key="view.title" :variant="grid === view.grid ? 'secondary' : 'tertiary'" :title="view.title" :aria-label="view.title" @click="grid = view.grid">
				<template #icon><Icon :path="view.icon" /></template>
			</NcButton>
		</template>
	</div>
	<p v-if="error" role="alert">{{ error }}</p>
	<p v-if="missing" role="alert">{{ t('filing', 'This saved filter no longer exists.') }}</p>
	<NcEmptyContent v-if="loaded && !count" :name="t('filing', 'No archive folders yet')" :description="t('filing', 'Choose the folders where your documents live. Then you can search their text here and get folder suggestions in the Inbox.')">
		<template #icon><Icon :path="mdiFolderOutline" /></template>
		<template #action><NcButton variant="primary" @click="emit('settings')">{{ t('filing', 'Open Settings') }}</NcButton></template>
	</NcEmptyContent>
	<div v-if="count && pending" class="status" role="status">
		<Icon :path="mdiClockOutline" />
		{{ paused ? t('filing', 'Indexing is paused in Settings.') : t('filing', '{count} items queued', { count: pending }) }}
	</div>
	<div v-if="count" class="layout" :class="{ split: selected }">
		<section class="results">
			<NcTextField v-model="query" type="search" :label="t('filing', 'Search names, senders and document text')" @update:model-value="search" />
			<NcButton class="filter-toggle" variant="tertiary" @click="showFilters = !showFilters">
				{{ showFilters ? t('filing', 'Hide filters') : t('filing', 'Filters ({count})', { count: filters.filter(f => f.value).length }) }}
			</NcButton>
			<div class="filters" :class="{ expanded: showFilters }">
				<template v-for="filter in filters" :key="filter.key">
					<NcCheckboxRadioSwitch v-if="filter.key === 'duplicates'" :model-value="!!filter.value" @update:model-value="filter.value = $event ? '1' : null">{{ filter.title }}</NcCheckboxRadioSwitch>
					<NcSelect v-else v-model="filter.value" :input-label="filter.title" :options="options[filter.key] || []" />
				</template>
			</div>
			<div class="toolbar">
				<small>{{ t('filing', '{count} documents', { count: total }) }}</small>
				<SaveFilter v-if="isSet(listing()) && !current" :view="listing()" />
				<NcButton variant="tertiary" @click="oldest = !oldest">{{ oldest ? t('filing', 'Oldest first') : t('filing', 'Newest first') }}</NcButton>
			</div>
			<div :class="{ grid }">
				<button v-for="doc in docs" :key="doc.id" class="doc" :class="{ current: selected?.id === doc.id }" @click="open(doc)">
					<img :src="thumb(doc)" alt="" loading="lazy">
					<span><b>{{ doc.path.split('/').pop() }}</b><small>{{ [doc.sender, doc.kind].filter(Boolean).join(' · ') }}</small><small v-if="doc.duplicate" class="duplicate"><Icon :path="mdiContentDuplicate" />{{ duplicates[doc.duplicate] }}</small></span>
					<small>{{ doc.date }}</small>
					<span v-if="doc.tags.length" class="tag">{{ doc.tags.join(', ') }}</span>
				</button>
			</div>
			<NcButton v-if="next !== null" :disabled="busy" @click="more">{{ t('filing', 'Show more') }}</NcButton>
		</section>
		<aside v-if="selected">
			<div class="toolbar">
				<h3>{{ t('filing', 'Details') }}</h3>
				<NcButton variant="tertiary" :aria-label="t('filing', 'Edit metadata')" @click="edit"><template #icon><Icon :path="mdiPencilOutline" /></template></NcButton>
				<NcButton variant="tertiary" :aria-label="t('filing', 'Close details')" @click="selected = null"><template #icon><Icon :path="mdiClose" /></template></NcButton>
			</div>
			<a :href="generateUrl('/f/{id}', { id: selected.id })" target="_blank" rel="noopener">
				<img :src="thumb(selected)" alt=""><b>{{ selected.path }}</b>
			</a>
			<div v-for="(label, key) in fields" :key="key" class="field">
				<NcTextField v-if="draft" v-model="draft[key]" :label="label" />
				<template v-else><small>{{ label }}</small>{{ selected[key] || '—' }}</template>
			</div>
			<div v-if="draft" class="toolbar">
				<NcButton variant="primary" :disabled="busy" @click="save">{{ t('filing', 'Save') }}</NcButton>
				<NcButton @click="draft = null">{{ t('filing', 'Cancel') }}</NcButton>
			</div>
			<p>{{ selected.tags.join(' · ') }}</p>
			<Duplicates v-if="selected.copies?.length" :key="selected.id" :document="selected" :initial="selected.copies" :offset="selected.next" :fields="fields" :kinds="duplicates" />
			<details><summary>{{ t('filing', 'Extracted text') }}</summary><p class="text">{{ selected.text || t('filing', 'No readable text') }}</p></details>
		</aside>
	</div>
</template>
<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { mdiClockOutline, mdiFolderOutline, mdiViewListOutline, mdiViewGridOutline, mdiPencilOutline, mdiClose, mdiContentDuplicate } from '@mdi/js'
import Icon from './Icon.vue'
import Duplicates from './Duplicates.vue'
import SaveFilter from './SaveFilter.vue'
import { api } from './api'
import { isSet, matching, saved } from './savedFilters.js'

const props = defineProps<{ target: { filter?: string, document?: number } }>()
const active = defineModel<string>('active')
const opened = defineModel<number>('opened')
const emit = defineEmits(['settings'])
type Doc = { id: number, revision: string, path: string, thumbnail?: string, text?: string, sender: string, kind: string, number: string, amount: string, date: string, tags: string[], failed: boolean, modified: number, duplicate: 'exact' | 'possible', copies?: Doc[], next: number | null }
const duplicates = { exact: t('filing', 'Identical file'), possible: t('filing', 'Possible duplicate') }
const fields = { sender: t('filing', 'Sender'), date: t('filing', 'Document date'), kind: t('filing', 'Document type'), number: t('filing', 'Reference'), amount: t('filing', 'Amount') }
const views = [{ grid: false, icon: mdiViewListOutline, title: t('filing', 'List view') }, { grid: true, icon: mdiViewGridOutline, title: t('filing', 'Grid view') }]
const filters = ref(['sender', 'kind', 'date', 'tags', 'folder', 'duplicates'].map((key, i) => ({ key, value: null as string | null, title: [fields.sender, fields.kind, t('filing', 'Month'), t('filing', 'Tag'), t('filing', 'Folder'), t('filing', 'Duplicates')][i] })))
const roots = ref<Record<string, string>>({})
const count = computed(() => Object.keys(roots.value).length)
const docs = ref<Doc[]>([])
const total = ref<number | string>(0)
const next = ref<number | null>(null)
const options = ref<Record<string, string[]>>({})
const selected = ref<Doc | null>(null)
const draft = ref<Record<string, string> | null>(null)
let request = 0
const loaded = ref(false)
const grid = ref(false)
const showFilters = ref(false)
const paused = ref(false)
const busy = ref(false)
const pending = ref(0)
const oldest = ref(false)
const query = ref('')
const missing = ref(false)
const error = ref('')
let timer: ReturnType<typeof setTimeout>
const thumb = (doc: Doc) => doc.thumbnail || generateUrl('/core/preview') + '?fileId=' + doc.id + '&x=180&y=230&a=1'
const listing = () => ({ search: query.value, oldest: oldest.value, filters: Object.fromEntries(filters.value.filter(f => f.value).map(f => [f.key, f.value])) })
async function load(action = 'list', id = 0, extra = {}) {
	const ticket = ++request
	busy.value = true
	error.value = ''
	try {
		const data = await api('library', { action, id, ...listing(), ...extra })
		if (ticket !== request) return
		roots.value = data.roots
		paused.value = data.paused
		pending.value = data.pending
		show(data, data.documents)
		loaded.value = true
		if (action !== 'list') selected.value = null
		if (action !== 'list') loadOptions()
	} catch {
		error.value = t('filing', 'Could not update the library. Check access and try again.')
	} finally {
		if (ticket === request) busy.value = false
	}
}
function show(data: { total: number | null, next: number | null }, documents: Doc[]) {
	docs.value = documents
	// Without a total the server has not checked the access to all of them yet.
	total.value = data.total ?? documents.length + (data.next === null ? '' : '+')
	next.value = data.next
}
async function more() {
	const ticket = ++request
	busy.value = true
	error.value = ''
	try {
		const data = await api('library', { ...listing(), offset: next.value })
		if (ticket !== request) return
		const known = new Set(docs.value.map(doc => doc.id))
		show(data, [...docs.value, ...data.documents.filter((doc: Doc) => !known.has(doc.id))])
	} catch {
		error.value = t('filing', 'Could not update the library. Check access and try again.')
	} finally {
		if (ticket === request) busy.value = false
	}
}
async function loadOptions() {
	try {
		options.value = (await api('library', { action: 'options' })).options
	} catch { /* The filters keep their previous options. */ }
}
function search() {
	selected.value = null
	clearTimeout(timer)
	timer = setTimeout(() => load(), 300)
}
async function open(doc: { id: number }) {
	try {
		const data = await api('library', { action: 'detail', id: doc.id })
		selected.value = data.documents.length ? { ...data.documents[0], copies: data.copies, next: data.next } : null
		draft.value = null
		if (!selected.value) error.value = t('filing', 'Document unavailable.')
	} catch { error.value = t('filing', 'Document unavailable.') }
}
function edit() {
	draft.value = Object.fromEntries(Object.keys(fields).map(key => [key, selected.value?.[key] || '']))
}
async function save() {
	const doc = selected.value!
	const changes = Object.fromEntries(Object.entries(draft.value!).filter(([key, value]) => value !== (doc[key] || '')))
	await load('edit', doc.id, { changes, revision: doc.revision })
	if (!error.value) await open(doc)
}
/** Shows the linked filter, or everything. The caller requests the list. */
function apply(target: typeof props.target) {
	const filter = saved.value.find(item => item.id === target.filter)
	missing.value = Boolean(target.filter && !filter)
	clearTimeout(timer)
	selected.value = null
	query.value = filter?.search ?? ''
	oldest.value = filter?.oldest ?? false
	for (const item of filters.value) item.value = filter?.filters[item.key] ?? null
	if (target.document) open({ id: target.document })
}
apply(props.target)
watch(() => props.target, apply)
watch([() => props.target, () => filters.value.map(filter => filter.value), oldest], () => load())
const current = computed(() => matching(saved.value, listing(), props.target.filter))
watch(() => current.value?.id, id => { active.value = id })
watch(() => selected.value?.id, id => { opened.value = id })
onMounted(() => {
	active.value = current.value?.id
	load()
	loadOptions()
})
onBeforeUnmount(() => clearTimeout(timer))
</script>
<style scoped>
.toolbar,.doc,.status { display:flex; align-items:center; gap:8px; flex-wrap:wrap }
.toolbar { margin-block:12px }
h2,h3,.toolbar>small { margin:0 auto 0 0 }
.doc { border-bottom:1px solid var(--color-border); padding:12px 4px }
.status,small { color:var(--color-text-maxcontrast); font-size:13px }
.status { margin-block:14px }
.layout.split { display:grid; grid-template-columns:minmax(0,1fr) 310px; gap:20px }
.filters { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(150px,100%),1fr)); gap:10px; margin-top:12px }
.filters :deep(.v-select.select) { min-width:0; width:100% }
.filters>* { min-width:0; align-self:end }
.doc { width:100%; text-align:start; background:none; color:inherit; border-radius:0 }
.doc:hover,.current { background:var(--color-background-hover) }
.doc img { width:42px; height:54px; object-fit:contain; border:1px solid var(--color-border) }
.doc span:first-of-type { min-width:0; flex:1 }
.doc b,.doc small { display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap }
small.duplicate { display:flex; align-items:center; gap:4px; color:var(--color-main-text); font-weight:bold }
.duplicate svg { width:16px; height:16px; flex-shrink:0 }
.tag { background:var(--color-primary-element-light); padding:3px 9px; border-radius:16px }
.grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(150px,1fr)); gap:12px }
.grid .doc { flex-direction:column; align-items:start; border:1px solid var(--color-border); border-radius:12px; padding:12px }
.grid .doc img { align-self:center; width:105px; height:136px }
.grid .doc span { max-width:100% }
aside { padding-inline-start:16px; border-inline-start:1px solid var(--color-border); overflow-wrap:anywhere }
aside img { display:block; margin:0 auto 12px; max-height:190px; max-width:100% }
.field { margin-block:10px }
.field small { display:block }
.text { white-space:pre-wrap }
summary { cursor:pointer }
@media(max-width:780px) { .layout.split { display:block } .split .results { display:none } aside { padding:0; border:0 } }
.filter-toggle { display:none }
@media(max-width:640px) {
	.heading { gap:2px }
	.heading h2 { font-size:20px }
	.filter-toggle { display:flex; margin-top:6px }
	.filters:not(.expanded),.doc > small,.doc .tag { display:none }
	.doc b { white-space:normal; overflow-wrap:anywhere }
	.doc span:first-of-type { width:100% }
	.grid { grid-template-columns:repeat(2,minmax(0,1fr)) }
}
</style>
