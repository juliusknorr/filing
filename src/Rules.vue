<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="bar">
		<h2>{{ editing ? (replacing ? t('filing', 'Edit rule') : t('filing', 'New rule')) : t('filing', 'Rules') }}</h2>
	</div>
	<div v-if="editing" class="rule">
		<h3>{{ t('filing', 'Automatic filing for {folder}', { folder: editing.watch.path }) }}</h3>
		<p>{{ t('filing', 'Move new PDFs and images you upload directly here without approval. Existing files stay in place. Names are preserved unless you specify a pattern.') }}</p>
		<template v-if="example">
			<p><b>{{ example }}</b></p>
			<NcButton :disabled="working" @click="toggleContent">{{ extracted ? t('filing', 'Use file name') : t('filing', 'Read document text with local OCR') }}</NcButton>
			<template v-if="extracted">
				<b>{{ usedOcr ? t('filing', 'Recognized text (OCR)') : t('filing', 'Embedded PDF text') }}</b>
				<div class="excerpt">{{ extracted }}</div>
				<p>{{ t('filing', 'Choose distinctive words. New uploads are checked locally. Unreadable documents and overlapping matches stay in Review.') }}</p>
			</template>
			<p v-if="hasText">{{ extracted ? t('filing', 'Suggest words sends the first 2,000 characters to your AI provider.') : t('filing', 'AI receives only this file name. Saved rules run locally without AI.') }}</p>
			<NcButton v-if="hasText" :disabled="working" @click="generateRule">{{ t('filing', 'Suggest words with AI') }}</NcButton>
			<small v-else-if="!extracted">{{ t('filing', 'Local suggestion. Connect a Nextcloud text provider for AI drafting.') }}</small>
		</template>
		<NcSelect v-else v-model="condition" :clearable="false" :options="conditions" :disabled="working" :input-label="t('filing', 'Match by')" />
		<template v-if="wordRule">
			<NcTextField v-model="terms" :disabled="working" :label="contentRule ? t('filing', 'Document must contain all these words (1–4)') : t('filing', 'File name must contain all these words (1–4)')" />
			<p>{{ t('filing', 'Whole words, in any order. Capitalization is ignored.') }}</p>
		</template>
		<NcTextField v-else v-model="prefix" :label="t('filing', 'File name starts with (case sensitive)')" placeholder="Telekom_" />
		<strong v-if="extracted" :class="{ matched: validDraft && !overlap }">{{ overlap ? t('filing', 'Another rule also matches this example.') : validDraft ? t('filing', 'Matches this document') : t('filing', 'Enter one to four words from this document, at least three characters each.') }}</strong>
		<div v-if="contentRule" class="naming">
			<NcTextField v-model="pattern" :disabled="working" :label="t('filing', 'New file name (optional)')" placeholder="{date} - Acme - {number}" />
			<small>{{ t('filing', 'Use {dateToken} for a single date and {numberToken} for the invoice number. Leave blank to keep the original name.', { dateToken: '{date}', numberToken: '{number}' }) }}</small>
			<b v-if="pattern && example">{{ proposed || t('filing', 'Check the pattern and make sure each field appears unambiguously in the document.') }}</b>
			<small v-if="pattern">{{ t('filing', 'Missing fields or duplicate names keep new files in Review.') }}</small>
		</div>
		<template v-else-if="editing.watch.path === folder">
			<b>{{ t('filing', 'Matches in this scan: {count}', { count: previewMatches.length }) }}</b>
			<small v-for="match in previewMatches.slice(0, 4)" :key="match.id">{{ match.basename }}</small>
			<strong v-if="overlap">{{ t('filing', 'Documents matching multiple rules stay in Review.') }}</strong>
		</template>
		<div class="bar">
			<NcButton @click="pickTarget">{{ t('filing', 'Choose destination') }}</NcButton>
			<b>{{ targetPath }}{{ targetPath ? subpath : '' }}</b>
		</div>
		<div class="routing">
			<NcSelect v-if="contentRule" v-model="group" :options="groups" :clearable="false" :disabled="working" :input-label="t('filing', 'Subfolders by document date')" />
			<NcSelectTags v-model="tags" :options-filter="assignable" :disabled="working" :input-label="t('filing', 'Nextcloud tags (optional)')" />
		</div>
		<small v-if="contentRule && group.id">{{ subpath || !example ? t('filing', 'Missing folders are created automatically. Uploads without a unique date stay in Review.') : t('filing', 'This example needs a single document date.') }}</small>
		<small v-if="tags.length">{{ t('filing', 'Undo restores the original path and keeps the tags.') }}</small>
		<p v-if="targetPath && prefix && !wordRule">{{ t('filing', 'New files starting with “{prefix}” will move to {folder} on the next background run.', { prefix, folder: targetPath }) }}</p>
		<div class="bar confirm">
			<NcButton variant="primary" :disabled="working || !targetPath || tags.length > 10 || (!!example && !!group.id && !subpath) || !validDraft || (contentRule && !!pattern && (!validPattern || (!!example && !proposed)))" @click="setRule(editing.watch.id)">{{ replacing ? t('filing', 'Save changes') : t('filing', 'Enable automatic filing') }}</NcButton>
			<NcButton variant="tertiary" :disabled="working" @click="closeEditor">{{ t('filing', 'Cancel') }}</NcButton>
		</div>
	</div>
	<template v-else>
		<p v-if="!watches.length">{{ t('filing', 'Watch a folder in Inbox to start creating rules.') }}</p>
		<section v-for="watch in watches" :key="watch.id" class="rule-list">
			<div class="bar">
				<h3>{{ watch.path || t('filing', 'Folder unavailable') }}</h3>
				<NcButton v-if="watch.path && watch.rules.length" :disabled="working" @click="emit('simulate', watch)">{{ t('filing', 'Test rules') }}</NcButton>
				<NcButton v-if="watch.path" :disabled="working || watch.rules.length >= 10" @click="editing = { watch }">
					<template #icon><Icon :path="mdiPlus" /></template>
					{{ t('filing', 'Add rule') }}
				</NcButton>
			</div>
			<p v-if="!watch.rules.length">{{ t('filing', 'No automatic filing rules yet.') }}</p>
			<article v-for="rule in watch.rules" :key="rule.generation" class="event">
				<Icon :path="rule.content ? mdiFileDocumentOutline : mdiFolderOpenOutline" />
				<div>
					<b>{{ rule.prefix || rule.words.join(' + ') }}</b>
					<small>{{ rule.content ? t('filing', 'Document text') : rule.prefix ? t('filing', 'File name starts with') : t('filing', 'File name contains') }}</small>
				</div>
				<div>
					{{ rule.destination || t('filing', 'Unavailable') }}{{ rule.grouping === 'month' ? '/YYYY/MM' : rule.grouping ? '/YYYY' : '' }}
					<small v-if="rule.pattern">{{ rule.pattern }}</small>
					<small v-if="rule.tags?.length">{{ rule.labels?.join(', ') || t('filing', 'Tag unavailable') }}</small>
				</div>
				<NcButton variant="tertiary" :disabled="working || !watch.path" :aria-label="t('filing', 'Edit rule')" :title="t('filing', 'Edit rule')" @click="editing = { watch, rule }">
					<template #icon><Icon :path="mdiPencilOutline" /></template>
				</NcButton>
				<NcButton variant="tertiary" :disabled="working" :aria-label="t('filing', 'Remove rule')" :title="t('filing', 'Remove rule')" @click="removing = rule.generation">
					<template #icon><Icon :path="mdiDeleteOutline" /></template>
				</NcButton>
				<div v-if="removing === rule.generation" class="bar removal">
					{{ t('filing', 'Remove this rule? Filed documents will stay in place.') }}
					<NcButton :disabled="working" @click="removing = ''">{{ t('filing', 'Cancel') }}</NcButton>
					<NcButton variant="error" :disabled="working" @click="setRule(watch.id, rule.generation)">{{ t('filing', 'Remove') }}</NcButton>
				</div>
			</article>
		</section>
	</template>
	<p v-if="serviceError" role="alert">{{ serviceError }}</p>
</template>

<script setup lang="ts">
import { computed, ref, watch as observe } from 'vue'
import { t } from '@nextcloud/l10n'
import { mdiDeleteOutline, mdiFileDocumentOutline, mdiFolderOpenOutline, mdiPencilOutline, mdiPlus } from '@mdi/js'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSelectTags from '@nextcloud/vue/components/NcSelectTags'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { FilePickerClosed } from '@nextcloud/dialogs'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import Icon from './Icon.vue'
import { api } from './api'
import { parent } from './destinations.js'
import { metadata, validName } from './filing.js'
import { candidates, draftRule, matches } from './rules.js'
import { folderPath } from './scan.js'
import { run } from './tasks'

type Row = { current: string, basename: string, id: string, etag: string }
type Rule = { grouping?: string, tags?: number[], labels?: string[], pattern?: string, content?: boolean, prefix: string, words: string[], destination: string, generation: string }
type Watch = { rules: Rule[], id: number, path: string }
// Opening the editor with a row prefills a rule from that reviewed document.
type Editing = { watch: Watch, rule?: Rule, row?: Row, destination?: string }

const props = defineProps<{ folder: string, rows: Row[], hasText: boolean, pick: () => Promise<string> }>()
const emit = defineEmits<{ simulate: [watch: Watch] }>()
const watches = defineModel<Watch[]>('watches', { required: true })
const editing = defineModel<Editing>('editing')
const working = defineModel<boolean>('working', { required: true })
const serviceError = defineModel<string>('error', { required: true })

const removing = ref('')
const replacing = ref('')
const conditions = [
	{ id: 'prefix', label: t('filing', 'File name starts with') },
	{ id: 'words', label: t('filing', 'File name contains') },
	{ id: 'content', label: t('filing', 'Document text') },
]
const condition = ref(conditions[0])
const wordRule = computed(() => !!example.value || condition.value.id !== 'prefix')
const contentRule = computed(() => example.value ? !!extracted.value : condition.value.id === 'content')
const prefix = ref('')
const targetPath = ref('')
const example = ref('')
const sample = ref<Row>()
const extracted = ref('')
const usedOcr = ref(false)
const tags = ref<number[]>([])
const assignable = (tag: { canAssign: boolean, userVisible: boolean }) => tag.userVisible && tag.canAssign
const groups = [
	{ id: '', label: t('filing', 'No subfolders') },
	{ id: 'year', label: t('filing', 'Year') },
	{ id: 'month', label: t('filing', 'Year / Month') },
]
const group = ref(groups[0])
const subpath = computed(() => group.value.id && fields.value.date
	? '/' + fields.value.date.split('-').slice(0, group.value.id === 'year' ? 1 : 2).join('/') : '')
const pattern = ref('')
const fields = ref<{ date?: string, number?: string }>({})
const validPattern = computed(() => {
	const format = pattern.value
	if (!format || format.trim() !== format || new TextEncoder().encode(format).length > 150
		|| !format.includes('{') || !/^(?:[\p{L}\p{N} _-]|\{date\}|\{number\})+$/u.test(format)) return false
	return true
})
const proposed = computed(() => {
	if (!validPattern.value) return ''
	const format = pattern.value
	const stem = format.replaceAll('{date}', fields.value.date || '{date}').replaceAll('{number}', fields.value.number || '{number}')
	const name = stem + example.value.slice(example.value.lastIndexOf('.'))
	return !stem.includes('{') && validName(example.value, name) ? name : ''
})

async function toggleContent() {
	if (!sample.value) return
	working.value = true
	serviceError.value = ''
	try {
		if (extracted.value) {
			group.value = groups[0]
			pattern.value = ''
			extracted.value = ''
			terms.value = candidates(example.value).slice(0, 2).join(' ')
		} else {
			const result = await api('extract', { fileId: Number(sample.value.id), revision: sample.value.etag })
			extracted.value = result.text
			fields.value = result.fields
			usedOcr.value = result.ocr
			terms.value = candidates(result.text, true).slice(0, 2).join(' ')
		}
	} catch {
		serviceError.value = t('filing', 'Could not read this document. Check local OCR tools and try a clear scan up to 6 pages and 10 MB.')
	} finally {
		working.value = false
	}
}
const terms = ref('')
const tokens = computed(() => terms.value.toLowerCase().trim().split(/\s+/).filter(Boolean))
const validDraft = computed(() => wordRule.value
	? tokens.value.length > 0 && tokens.value.length <= 4 && tokens.value.every(word => /^\p{L}[\p{L}\p{N}]{2,39}$/u.test(word)) && (!example.value || matches(extracted.value || example.value, tokens.value, !!extracted.value))
	: prefix.value.trim().length >= 3)
const previewMatches = computed(() => props.rows.filter(row => parent(row) === editing.value?.watch.path
	&& (extracted.value ? row.id === sample.value?.id && validDraft.value : wordRule.value ? matches(row.basename, tokens.value) : prefix.value && row.basename.startsWith(prefix.value))))
const overlap = computed(() => previewMatches.value.some(row => editing.value?.watch.rules.some(rule => rule.generation !== replacing.value && (
	rule.content ? matches(extracted.value, rule.words, true) : rule.prefix ? row.basename.startsWith(rule.prefix) : matches(row.basename, rule.words)))))

async function generateRule() {
	working.value = true
	serviceError.value = ''
	try {
		terms.value = (await draftRule(extracted.value.slice(0, 2000) || example.value, run, !!extracted.value)).join(' ')
	} catch {
		serviceError.value = t('filing', 'No reliable AI suggestion. Choose distinctive words from the example.')
	} finally {
		working.value = false
	}
}
function closeEditor() {
	editing.value = undefined
	removing.value = replacing.value = extracted.value = serviceError.value = ''
}

observe(editing, value => {
	if (!value) return
	const { rule, row } = value
	removing.value = ''
	replacing.value = rule?.generation ?? ''
	condition.value = conditions[rule?.content ? 2 : rule?.words?.length ? 1 : 0]
	tags.value = rule?.labels === null ? [] : [...(rule?.tags ?? [])]
	group.value = groups.find(item => item.id === rule?.grouping) ?? groups[0]
	pattern.value = rule?.pattern ?? ''
	sample.value = row
	fields.value = {}
	extracted.value = ''
	example.value = row?.basename ?? ''
	terms.value = row ? candidates(row.basename).slice(0, 2).join(' ') : rule?.words?.join(' ') ?? ''
	prefix.value = rule?.prefix ?? ''
	targetPath.value = value.destination ?? rule?.destination ?? ''
	serviceError.value = rule?.labels === null ? t('filing', 'Some tags are unavailable. Select tags again before saving.') : ''
}, { immediate: true })

async function pickTarget() {
	try {
		targetPath.value = folderPath(await props.pick())
	} catch (error) {
		if (!(error instanceof FilePickerClosed)) serviceError.value = t('filing', 'Could not open folder.')
	}
}

async function setRule(id: number, remove = '') {
	working.value = true
	try {
		const target = !remove ? Number((await getClient().stat(getRootPath() + targetPath.value, metadata)).data.props.fileid) : 0
		await api('rule', { id, replace: remove ? '' : replacing.value, prefix: wordRule.value ? '' : prefix.value, target, tags: tags.value, grouping: contentRule.value ? group.value.id : '', pattern: contentRule.value ? pattern.value : '', content: contentRule.value, words: wordRule.value ? tokens.value : [], remove })
		closeEditor()
		watches.value = await api('watches')
		serviceError.value = ''
	} catch {
		serviceError.value = t('filing', 'Check the destination and matching conditions. Each inbox accepts up to ten distinct rules.')
	} finally {
		working.value = false
	}
}
</script>

<style scoped>
.naming { display: grid; gap: 5px; margin-block: 12px; overflow-wrap: anywhere; }
.excerpt { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 120px; overflow: auto; padding: 12px; background: var(--color-main-background); border-radius: 8px; }
.rule-list { margin-bottom: 32px; }
.rule-list .event { display: grid; grid-template-columns: auto minmax(0, 1fr) minmax(0, 1.4fr) auto auto; gap: 8px; }
.rule-list .event > div:first-of-type { min-width: 0; }
.removal { grid-column: 1 / -1; justify-content: flex-end; }
@media (max-width: 740px) {
	.rule-list .event { grid-template-columns: auto minmax(0, 1fr) auto auto; gap: 4px; }
	.rule-list .event > div:nth-of-type(2) { grid-column: 2 / -1; grid-row: 2; }
}
.rule-list .bar { margin-bottom: 0; }
.rule { display: grid; gap: 10px; padding: 18px; border-radius: 12px; background: var(--color-background-dark); }
.rule .bar { margin-block: 4px; }
.rule > :is(p, h3) { margin-block: 2px; }
.confirm { justify-content: flex-end; margin-bottom: 0; }
.event { display: flex; align-items: center; flex-wrap: wrap; gap: 12px; padding: 16px 0; border-bottom: 1px solid var(--color-border); }
.event > div:first-of-type { flex: 1; min-width: 140px; }
.event svg { color: var(--color-primary-element); }
.bar h2, .bar h3 { margin: 0 auto 0 0; }
small, strong { display: block; font-size: 13px; font-weight: normal; color: var(--color-text-maxcontrast); }
p, h3 { margin: 16px 0; }
strong { display: block; color: var(--color-text-error); }
strong.matched { color: var(--color-text-success, var(--color-main-text)); }
.bar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
.routing { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr)); gap: 12px; margin-block: 12px; }
</style>
