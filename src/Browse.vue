<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="bar">
		<h2>{{ t('filing', 'Browse') }}</h2>
		<NcButton v-if="checking" @click="cancelled = true">{{ t('filing', 'Stop') }}</NcButton>
		<NcButton v-else-if="entries.some(item => item.type === 'file')" :disabled="loading" @click="inspect">{{ t('filing', 'Analyze folder') }}</NcButton>
		<NcButton :disabled="loading || checking" @click="choose">{{ t('filing', 'Choose folder') }}</NcButton>
	</div>
	<div class="bar">
		<NcButton :disabled="loading || checking || path === '/'" @click="open(path.slice(0, path.lastIndexOf('/')) || '/')">
			<template #icon><Icon :path="mdiArrowUp" /></template>
			{{ t('filing', 'Up') }}
		</NcButton>
		<b>{{ path }}</b>
	</div>
	<NcTextField v-model="query" type="search" :label="analyzed ? t('filing', 'Search names and document text') : t('filing', 'Search this folder')" />
	<p role="status">{{ progress || t('filing', 'Analyze this folder locally for full-text search, filters and duplicate checks.') }}</p>
	<div v-if="analyzed" class="filters">
		<NcSelect v-for="filter in filters" :key="filter.key" v-model="filter.selected" :options="options(filter.key)" :input-label="filter.title" />
		<NcCheckboxRadioSwitch v-model="onlyCopies">{{ t('filing', 'Duplicates ({count})', { count: copies.size }) }}</NcCheckboxRadioSwitch>
	</div>
	<p role="status" v-if="loading">{{ t('filing', 'Reading folder…') }}</p>
	<p v-else-if="failed">{{ t('filing', 'Could not open this folder. Choose another folder or check your access.') }}</p>
	<p v-else-if="!items.length">{{ t('filing', 'No matching folders, PDFs or images.') }}</p>
	<template v-else>
		<h3 v-if="directories.length">{{ t('filing', 'Folders') }}</h3>
		<div class="tiles">
			<NcButton v-for="item in directories" :key="item.basename" :disabled="checking" @click="open(child(item.basename))">
				<template #icon><Icon :path="mdiFolder" /></template>
				{{ item.basename }}
			</NcButton>
		</div>
		<h3 v-if="files.length">{{ t('filing', 'Documents') }}</h3>
		<a v-for="item in files" :key="item.basename" class="document" :href="generateUrl('/f/{id}', { id: item.props.fileid })" target="_blank" rel="noopener">
			<img v-if="item.thumbnail || !item.noPreview" :src="item.thumbnail || generateUrl('/core/preview') + '?fileId=' + item.props.fileid + '&x=96&y=120&a=1'" width="48" height="60" loading="lazy" alt="" @error="item.noPreview = true">
			<Icon v-else :path="mdiFileDocumentOutline" />
			<div>
				<b>{{ item.basename }}</b>
				<small>{{ [item.sender, item.date, item.kind, ...(item.tags || [])].filter(Boolean).join(' · ') }}</small>
				<small v-if="copies.has(item.basename)" class="duplicate">
					{{ copies.get(item.basename).exact ? t('filing', 'Identical file') : t('filing', 'Possible duplicate invoice') }} · {{ copies.get(item.basename).peers.join(', ') }}
				</small>
			</div>
			<Icon :path="mdiOpenInNew" />
		</a>
		<NcButton v-if="items.length > limit" @click="limit += 60">{{ t('filing', 'Show more') }}</NcButton>
	</template>
</template>
<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import { FilePickerClosed } from '@nextcloud/dialogs'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcButton from '@nextcloud/vue/components/NcButton'
import { mdiFolder, mdiArrowUp, mdiFileDocumentOutline, mdiOpenInNew } from '@mdi/js'
import { metadata } from './filing.js'
import { folderPath } from './scan.js'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { api } from './api'
import { describe, duplicates } from './catalog.js'
import Icon from './Icon.vue'

const props = defineProps<{ initial: string, pick: () => Promise<string> }>()
const emit = defineEmits<{ opened: [path: string] }>()
const path = ref(props.initial || '/')
const query = ref('')
const loading = ref(false)
const failed = ref(false)
const limit = ref(60)
type Entry = { basename: string, type: string, etag: string, props: { fileid: string }, text?: string, kind?: string, date?: string, tags?: string[], sender?: string, thumbnail?: string, noPreview?: boolean }
const entries = ref<Entry[]>([])
const checking = ref(false)
const cancelled = ref(false)
const analyzed = ref(false)
const onlyCopies = ref(false)
const progress = ref('')
const filters = ref([
	{ key: 'sender', title: t('filing', 'Likely sender'), selected: null },
	{ key: 'date', title: t('filing', 'Document date'), selected: null },
	{ key: 'kind', title: t('filing', 'Document type'), selected: null },
	{ key: 'tags', title: t('filing', 'Tag'), selected: null },
] as { key: 'sender' | 'date' | 'kind' | 'tags', title: string, selected: string | null }[])
function options(key: typeof filters.value[number]['key']) {
	return [...new Set(entries.value.flatMap(item => item[key] || []))].sort()
}
const copies = computed(() => duplicates(entries.value))
const items = computed(() => entries.value.filter(item => {
	if (onlyCopies.value && !copies.value.has(item.basename)) return false
	if (!filters.value.every(({ key, selected }) => !selected || (key === 'tags' ? item.tags?.includes(selected) : item[key] === selected))) return false
	return [item.basename, item.text, ...(item.tags || [])].some(value => value?.toLowerCase().includes(query.value.toLowerCase()))
}))
onBeforeUnmount(() => { cancelled.value = true })
async function inspect() {
	checking.value = true
	cancelled.value = false
	let checked = 0
	let unreadable = 0
	const files = entries.value.filter(item => item.type === 'file')
	const kinds = { invoice: t('filing', 'Invoice'), receipt: t('filing', 'Receipt'), contract: t('filing', 'Contract'), other: t('filing', 'Other') }
	for (const item of files) {
		if (cancelled.value) break
		progress.value = t('filing', 'Reading {current} of {total}', { current: checked + 1, total: files.length })
		try {
			const data = await api('inspect', { fileId: Number(item.props.fileid), revision: item.etag })
			const { sender, kind } = describe(data.text)
			Object.assign(item, data, { sender, kind: kinds[kind] })
			if (!data.text) unreadable++
		} catch {
			unreadable++
		}
		checked++
	}
	analyzed.value = true
	checking.value = false
	progress.value = t('filing', 'Checked {count} of {total} documents · {skipped} without readable text', { count: checked, total: files.length, skipped: unreadable })
}
const visible = computed(() => items.value.slice(0, limit.value))
const directories = computed(() => visible.value.filter(item => item.type === 'directory'))
const files = computed(() => visible.value.filter(item => item.type === 'file'))
const child = (name: string) => (path.value === '/' ? '' : path.value) + '/' + name

async function choose() {
	try {
		await open(await props.pick())
	} catch (error) {
		if (!(error instanceof FilePickerClosed)) failed.value = true
	}
}

async function open(input: string) {
	loading.value = true
	failed.value = false
	entries.value = []
	progress.value = query.value = ''
	analyzed.value = onlyCopies.value = false
	for (const filter of filters.value) filter.selected = null
	limit.value = 60
	try {
		path.value = folderPath(input)
		const result = await getClient().getDirectoryContents(getRootPath() + path.value, metadata)
		entries.value = result.data.filter((item: Entry) => !item.basename.startsWith('.')
			&& (item.type === 'directory' || /\.(pdf|png|jpe?g)$/i.test(item.basename)))
			.sort((a: Entry, b: Entry) => a.type.localeCompare(b.type) || a.basename.localeCompare(b.basename))
		emit('opened', path.value)
	} catch {
		failed.value = true
	} finally {
		loading.value = false
	}
}
onMounted(() => open(path.value))
</script>
<style scoped>
.bar { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-bottom: 16px; }
.bar h2 { margin: 0 auto 0 0; }
h3 { font-size: 17px; margin: 24px 0 12px; }
.filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(175px, 100%), 1fr)); align-items: end; gap: 10px; }
.filters :deep(.v-select.select) { min-width: 0; width: 100%; }
.filters > * { min-width: 0; }
.document img { border: 1px solid var(--color-border); object-fit: contain; flex-shrink: 0; }
.document div { min-width: 0; overflow-wrap: anywhere; }
small { display: block; color: var(--color-text-maxcontrast); }
.duplicate { color: var(--color-main-text); font-weight: bold; }
.tiles { display: flex; flex-wrap: wrap; gap: 8px; }
.document { display: flex; align-items: center; gap: 12px; padding: 14px; border-radius: var(--border-radius-large); }
svg { flex-shrink: 0; }
.document svg:last-child { margin-inline-start: auto; color: var(--color-text-maxcontrast); }
.document:hover { background: var(--color-background-hover); }
</style>
