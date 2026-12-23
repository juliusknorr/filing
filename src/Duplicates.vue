<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="copies">
		<h4>{{ t('filing', 'Duplicates') }}</h4>
		<div v-for="copy in copies" :key="copy.id" class="copy">
			<div>
				<b>{{ copy.path }}</b>
				<small>{{ kinds[copy.duplicate] }}</small>
				<small>{{ copy.date || t('filing', 'Modified {date}', { date: modified(copy) }) }}</small>
			</div>
			<NcButton variant="tertiary" :title="t('filing', 'Compare')" :aria-label="t('filing', 'Compare with {path}', { path: copy.path })" @click="other = copy">
				<template #icon><Icon :path="mdiCompare" /></template>
			</NcButton>
			<NcButton variant="tertiary" :href="link(copy)" target="_blank" :title="t('filing', 'Open in Files')" :aria-label="t('filing', 'Open {path} in Files', { path: copy.path })">
				<template #icon><Icon :path="mdiOpenInNew" /></template>
			</NcButton>
		</div>
		<NcButton v-if="next !== null" :disabled="busy" @click="more">{{ t('filing', 'Show more') }}</NcButton>
		<p v-if="error" role="alert">{{ t('filing', 'Could not load more duplicates. Try again.') }}</p>
		<NcDialog v-if="other" size="full" :name="t('filing', 'Compare documents')" @update:open="!$event && (other = null)">
			<div class="compare">
				<p>{{ other.duplicate === 'exact' ? t('filing', 'Both files have identical content.') : t('filing', 'Both documents have the same sender and reference. Their content can differ.') }}</p>
				<table>
					<tbody>
						<tr v-for="row in differences(described(document), described(other))" :key="row.key" :class="{ different: row.different }">
							<th scope="row">{{ labels[row.key] }}<small v-if="row.different">{{ t('filing', 'Different') }}</small></th>
							<td v-for="(value, i) in row.values" :key="i">{{ value || '-' }}</td>
						</tr>
					</tbody>
				</table>
				<div class="previews">
					<section v-for="doc in [document, other]" :key="doc.id" :aria-label="doc.path">
						<b>{{ doc.path }}</b>
						<DocumentPreview :id="String(doc.id)" :path="doc.path" :name="name(doc)" :etag="doc.revision" />
					</section>
				</div>
			</div>
		</NcDialog>
	</section>
</template>
<script setup lang="ts">
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import { mdiCompare, mdiOpenInNew } from '@mdi/js'
import DocumentPreview from './DocumentPreview.vue'
import Icon from './Icon.vue'
import { api } from './api'
import { differences } from './catalog.js'

type Doc = { id: number, revision: string, path: string, modified: number, tags: string[], date?: string, duplicate: 'exact' | 'possible' }
const props = defineProps<{ document: Doc, initial: Doc[], offset: number | null, fields: Record<string, string>, kinds: Record<string, string> }>()
const copies = ref(props.initial)
const next = ref(props.offset)
const other = ref<Doc | null>(null)
const busy = ref(false)
const error = ref(false)
const labels: Record<string, string> = { name: t('filing', 'Name'), folder: t('filing', 'Folder'), modified: t('filing', 'Modified'), ...props.fields, tags: t('filing', 'Tags') }
const link = (doc: Doc) => generateUrl('/f/{id}', { id: doc.id })
const name = (doc: Doc) => doc.path.split('/').pop()!
const modified = (doc: Doc) => new Date(doc.modified * 1000).toLocaleString()
const described = (doc: Doc) => ({
	name: name(doc),
	folder: doc.path.slice(0, doc.path.lastIndexOf('/')) || '/',
	modified: modified(doc),
	...Object.fromEntries(Object.keys(props.fields).map(key => [key, doc[key as keyof Doc]])),
	tags: [...doc.tags].sort().join(', '),
})
watch(() => props.initial, () => {
	copies.value = props.initial
	next.value = props.offset
})
async function more() {
	busy.value = true
	error.value = false
	try {
		const data = await api('library', { action: 'detail', id: props.document.id, offset: next.value })
		const known = new Set(copies.value.map(copy => copy.id))
		copies.value = [...copies.value, ...(data.copies ?? []).filter((copy: Doc) => !known.has(copy.id))]
		next.value = data.next ?? null
	} catch {
		error.value = true
	} finally {
		busy.value = false
	}
}
</script>
<style scoped>
h4 { margin:16px 0 4px }
small { display:block; color:var(--color-text-maxcontrast) }
.copy { display:flex; align-items:center; gap:4px; padding-block:8px; border-bottom:1px solid var(--color-border) }
.copy>div { flex:1; min-width:0; overflow-wrap:anywhere }
.compare { padding-bottom:16px; overflow-wrap:anywhere }
table { width:100%; table-layout:fixed; margin-block:12px }
th,td { padding:6px 8px; text-align:start; vertical-align:top; white-space:normal; border-bottom:1px solid var(--color-border) }
th { width:18%; font-weight:normal; color:var(--color-text-maxcontrast) }
.different { background:var(--color-background-dark) }
.different td { font-weight:bold }
.previews { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:16px }
.previews b { display:block; margin-bottom:8px }
@media(max-width:640px) {
	.previews { grid-template-columns:minmax(0,1fr) }
	th { width:28% }
}
</style>
