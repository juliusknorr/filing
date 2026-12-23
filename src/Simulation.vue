<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="tools">
		<h2>{{ t('filing', 'Test rules') }}</h2>
		<NcButton v-if="busy" @click="stop = true">{{ t('filing', 'Stop') }}</NcButton>
		<NcButton v-else variant="tertiary" @click="emit('close')">{{ t('filing', 'Back to rules') }}</NcButton>
	</div>
	<b>{{ inbox.path }}</b>
	<p role="status">{{ message }}</p>
	<div v-if="!busy && ready.length" class="tools">
		<NcCheckboxRadioSwitch v-if="!confirming" :model-value="selected.length === ready.length" @update:model-value="selectAll">
			{{ t('filing', 'Select all ready documents') }}
		</NcCheckboxRadioSwitch>
		<template v-if="confirming">
			<b>{{ t('filing', 'Move and apply rules to {count} documents now?', { count: selected.length }) }}</b>
			<NcButton variant="tertiary" @click="confirming = false">{{ t('filing', 'Cancel') }}</NcButton>
			<NcButton variant="primary" @click="apply">{{ t('filing', 'Confirm filing') }}</NcButton>
		</template>
		<NcButton v-else variant="primary" :disabled="!selected.length" @click="confirming = true">{{ t('filing', 'File selected ({count})', { count: selected.length }) }}</NcButton>
	</div>
	<article v-for="row in results" :key="row.id">
		<NcCheckboxRadioSwitch v-if="row.status === 'ready'" v-model="row.checked" :disabled="busy || confirming">{{ row.basename }}</NcCheckboxRadioSwitch>
		<b v-else>{{ row.basename }}</b>
		<div>{{ row.path }}<small>{{ [row.conditions && summary(row), ...(row.tags || [])].filter(Boolean).join(' · ') }}</small></div>
		<span>{{ labels[row.status] }}</span>
	</article>
</template>
<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import { metadata } from './filing.js'
import { preview } from './preview.js'
import { api } from './api'

const props = defineProps<{ inbox: { id: number, path: string } }>()
const emit = defineEmits<{ close: [], busy: [value: boolean], filed: [id: string] }>()
const labels: Record<string, string> = {
	ready: t('filing', 'Ready'), collision: t('filing', 'Name conflict'), blocked: t('filing', 'Unavailable'),
	unmatched: t('filing', 'No unique match'), fields: t('filing', 'Missing or ambiguous fields'),
	unreadable: t('filing', 'Unreadable'), changed: t('filing', 'Changed since preview'),
	filed: t('filing', 'Filed'), untagged: t('filing', 'Filed without tags'), error: t('filing', 'Check Files'),
}
type Condition = { op: string, value: string }
type Result = { id: string, basename: string, etag: string, checked: boolean, status: string, path?: string, conditions?: Condition[], match?: string, tags?: string[], token?: string }
const results = ref<Result[]>([])
const ready = computed(() => results.value.filter(row => row.status === 'ready'))
const selected = computed(() => ready.value.filter(row => row.checked))
const busy = ref(false)
const stop = ref(false)
const confirming = ref(false)
const message = ref('')
function summary({ conditions = [], match }: Result) {
	const terms = (excluded: boolean) => conditions.filter(({ op }) => (op === 'excludes') === excluded)
		.map(({ op, value }) => op === 'starts' ? value : value.replaceAll(' ', excluded ? ', ' : ' + '))
	return [terms(false).join(match === 'any' ? ' ' + t('filing', 'or') + ' ' : ' · '), ...terms(true).map(words => t('filing', 'not {words}', { words }))].join(' · ')
}
function selectAll(value: boolean) {
	for (const row of ready.value) row.checked = value
}
function running(value: boolean) {
	busy.value = value
	emit('busy', value)
}
async function processRow(row: Result, approval = '') {
	try {
		return await api('simulate', { folderId: props.inbox.id, fileId: Number(row.id), revision: row.etag, approval })
	} catch {
		return { status: 'error' }
	}
}
onMounted(async () => {
	running(true)
	try {
		const response = await getClient().getDirectoryContents(getRootPath() + props.inbox.path, metadata)
		const files = preview(response.data)
		const targets = new Map<string, Result>()
		for (const file of files) {
			if (stop.value) break
			message.value = t('filing', 'Checking {name} ({current}/{total})', { name: file.basename, current: results.value.length + 1, total: files.length })
			const row = { ...file, checked: false, ...await processRow(file as Result) }
			results.value.push(row)
			if (row.status !== 'ready') continue
			const key = row.path.toLowerCase()
			const previous = targets.get(key)
			if (previous) {
				previous.status = results.value[results.value.length - 1].status = 'collision'
			} else targets.set(key, results.value[results.value.length - 1])
		}
		message.value = stop.value ? t('filing', 'Preview stopped. No files changed.') : t('filing', '{ready} of {total} ready. No files changed.', { ready: ready.value.length, total: files.length })
		if (stop.value) results.value = []
	} catch {
		message.value = t('filing', 'Could not preview this folder.')
	} finally {
		running(false)
	}
})
async function apply() {
	confirming.value = false
	running(true)
	stop.value = false
	let count = 0
	try {
		for (const row of selected.value.slice()) {
			if (stop.value) break
			message.value = t('filing', 'Filing {name}', { name: row.basename })
			row.status = (await processRow(row, row.token)).status
			if (['filed', 'untagged'].includes(row.status)) {
				count++
				emit('filed', row.id)
			}
		}
		message.value = t('filing', 'Filed {count}. See History to undo individual moves.', { count })
	} finally {
		running(false)
	}
}
</script>
<style scoped>
.tools { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-block: 12px; }
.tools > :first-child { margin-inline-end: auto; }
article { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr) minmax(100px, .6fr); align-items: center; gap: 10px; padding-block: 14px; border-bottom: 1px solid var(--color-border); }
small { display: block; color: var(--color-text-maxcontrast); }
@media (max-width: 700px) { article { grid-template-columns: 1fr; gap: 4px; } }
</style>
