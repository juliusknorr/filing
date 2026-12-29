<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="bar">
		<NcButton v-if="!editing" variant="tertiary" :aria-label="t('filing', 'Back to Settings')" :title="t('filing', 'Back to Settings')" :disabled="working" @click="emit('close')">
			<template #icon><Icon :path="mdiArrowLeft" /></template>
		</NcButton>
		<h2>{{ editing ? (replacing ? t('filing', 'Edit rule') : t('filing', 'New rule')) : t('filing', 'Rules for {folder}', { folder: watch.path || t('filing', 'Folder unavailable') }, undefined, plain) }}</h2>
	</div>
	<div v-if="editing" class="rule">
		<h3>{{ t('filing', 'Automatic filing for {folder}', { folder: watch.path }, undefined, plain) }}</h3>
		<p>{{ t('filing', 'Move new PDFs and images you upload directly here without approval. Existing files stay in place. Names are preserved unless you specify a pattern.') }}</p>
		<template v-if="example">
			<p><b>{{ example }}</b></p>
			<NcButton v-if="!extracted || conditions.length === 1" :disabled="working" @click="toggleContent">{{ reading ? t('filing', 'Use file name') : t('filing', 'Read document text with local OCR') }}</NcButton>
			<template v-if="reading">
				<b>{{ usedOcr ? t('filing', 'Recognized text (OCR)') : t('filing', 'Embedded PDF text') }}</b>
				<div class="excerpt">{{ extracted }}</div>
				<p>{{ t('filing', 'Choose distinctive words. New uploads are checked locally. Unreadable documents and overlapping matches stay in the Inbox.') }}</p>
			</template>
			<p v-if="hasText">{{ reading ? t('filing', 'Suggest words sends the first 2,000 characters to your AI provider.') : t('filing', 'AI receives only this file name. Saved rules run locally without AI.') }}</p>
			<NcButton v-if="hasText" :disabled="working || !suggestable" @click="generateRule">{{ t('filing', 'Suggest words with AI') }}</NcButton>
			<small v-else-if="!reading">{{ t('filing', 'Local suggestion. Connect a Nextcloud text provider for AI drafting.') }}</small>
		</template>
		<NcSelect v-if="included.length > 1" v-model="match" class="match" :clearable="false" :options="matchOptions" :disabled="working" :input-label="t('filing', 'File documents that match')" />
		<div v-for="(condition, position) in conditions" :key="condition.key" class="condition">
			<NcSelect v-model="condition.kind" :clearable="false" :options="kinds" :disabled="working" :aria-label-combobox="t('filing', 'Match by')" />
			<NcTextField v-model="condition.value" :disabled="working" :label="valueLabel(condition.kind.id)" />
			<NcButton v-if="conditions.length > 1" variant="tertiary" :disabled="working" :aria-label="t('filing', 'Remove condition')" :title="t('filing', 'Remove condition')" @click="conditions.splice(position, 1)">
				<template #icon><Icon :path="mdiClose" /></template>
			</NcButton>
		</div>
		<small v-if="wordRule">{{ t('filing', 'Whole words with at least three characters, in any order. Capitalization is ignored.') }}</small>
		<small v-if="!included.length">{{ t('filing', 'Add at least one condition that is not an exclusion.') }}</small>
		<small v-else-if="included.length < conditions.length">{{ t('filing', 'Exclusions always apply. Documents whose text is needed but cannot be read stay in the Inbox.') }}</small>
		<NcButton variant="tertiary" :disabled="working || conditions.length >= 10" @click="conditions.push(newCondition(reading ? 'text contains' : 'name contains'))">
			<template #icon><Icon :path="mdiPlus" /></template>
			{{ t('filing', 'Add condition') }}
		</NcButton>
		<strong v-if="example && contentRule" :class="{ matched: validDraft && !overlap }">{{ !extracted ? t('filing', 'Read the document text to check these conditions.') : overlap ? overlapMessage : validDraft ? t('filing', 'Matches this document') : t('filing', 'These conditions do not match this document. Use one to four words per condition.') }}</strong>
		<div v-if="contentRule" class="naming">
			<NcTextField v-model="pattern" :disabled="working" :label="t('filing', 'New file name (optional)')" placeholder="{date} - Acme - {number}" />
			<small>{{ t('filing', 'Use {dateToken} for a single date and {numberToken} for the invoice number. Leave blank to keep the original name.', { dateToken: '{date}', numberToken: '{number}' }) }}</small>
			<b v-if="pattern && example">{{ proposed || t('filing', 'Check the pattern and make sure each field appears unambiguously in the document.') }}</b>
			<small v-if="pattern">{{ t('filing', 'Missing fields or duplicate names keep new files in the Inbox.') }}</small>
		</div>
		<template v-else>
			<b>{{ t('filing', 'Matches in this folder: {count}', { count: previewMatches.length }) }}</b>
			<small v-for="match in previewMatches.slice(0, 4)" :key="match.id">{{ match.basename }}</small>
			<strong v-if="overlap">{{ overlapMessage }}</strong>
		</template>
		<div class="bar">
			<NcButton @click="pickTarget">{{ t('filing', 'Choose destination') }}</NcButton>
			<b>{{ targetPath }}{{ targetPath ? subpath : '' }}</b>
		</div>
		<div class="routing">
			<NcSelect v-if="contentRule" v-model="group" :options="groups" :clearable="false" :disabled="working" :input-label="t('filing', 'Subfolders by document date')" />
			<NcTextField v-model="priority" type="number" min="1" max="9" step="1" :disabled="working" :label="t('filing', 'Priority (1 to 9, higher wins)')" />
			<NcSelectTags v-model="tags" :options-filter="assignable" :disabled="working" :input-label="t('filing', 'Nextcloud tags (optional)')" />
		</div>
		<small v-if="contentRule && group.id">{{ subpath || !example ? t('filing', 'Missing folders are created automatically. Uploads without a unique date stay in the Inbox.') : t('filing', 'This example needs a single document date.') }}</small>
		<small v-if="tags.length">{{ t('filing', 'Undo restores the original path and keeps the tags.') }}</small>
		<p v-if="targetPath && prefix">{{ t('filing', 'New files starting with “{prefix}” will move to {folder} on the next background run.', { prefix, folder: targetPath }) }}</p>
		<div class="bar confirm">
			<NcButton variant="primary" :disabled="working || !targetPath || tags.length > 10 || (!!example && !!group.id && !subpath) || !validDraft || !validPriority || (contentRule && !!pattern && (!validPattern(pattern) || (!!example && !proposed)))" @click="setRule()">{{ replacing ? t('filing', 'Save changes') : t('filing', 'Enable automatic filing') }}</NcButton>
			<NcButton variant="tertiary" :disabled="working" @click="closeEditor">{{ t('filing', 'Cancel') }}</NcButton>
		</div>
	</div>
	<div v-show="!editing">
		<section class="rule-list">
			<div v-if="watch.path" class="bar">
				<NcButton :disabled="working || watch.rules.length >= 10" @click="editing = {}">
					<template #icon><Icon :path="mdiPlus" /></template>
					{{ t('filing', 'Add rule') }}
				</NcButton>
				<NcButton :disabled="working || watch.rules.length >= 10" @click="suggesting = true">
					<template #icon><Icon :path="mdiLightbulbOutline" /></template>
					{{ t('filing', 'Suggest rules') }}
				</NcButton>
				<NcButton v-if="watch.rules.length" :disabled="working" @click="emit('simulate')">{{ t('filing', 'Test rules') }}</NcButton>
			</div>
			<Suggestions v-if="suggesting && watch.path && watch.rules.length < 10" :watch="watch" :has-text="hasText" :disabled="working"
				@review="editing = { rule: $event }" @close="suggesting = false" />
			<p v-if="!watch.rules.length">{{ t('filing', 'No automatic filing rules yet.') }}</p>
			<article v-for="rule in watch.rules" :key="rule.generation" class="event" :class="{ off: !rule.enabled }">
				<Icon :path="rule.conditions.some(({ field }) => field === 'text') ? mdiFileDocumentOutline : mdiFolderOpenOutline" />
				<div>
					<small v-if="rule.match === 'any'">{{ t('filing', 'Any condition') }}</small>
					<template v-for="(item, position) in rule.conditions" :key="position">
						<b>{{ item.op === 'starts' ? item.value : item.value.replaceAll(' ', item.op === 'excludes' ? ', ' : ' + ') }}</b>
						<small>{{ kinds.find(({ id }) => id === item.field + ' ' + item.op)?.label }}</small>
					</template>
					<small v-if="rule.priority !== 5">{{ t('filing', 'Priority {priority}', { priority: rule.priority }) }}</small>
				</div>
				<div>
					{{ rule.destination || t('filing', 'Unavailable') }}{{ rule.grouping === 'month' ? '/YYYY/MM' : rule.grouping ? '/YYYY' : '' }}
					<small v-if="rule.pattern">{{ rule.pattern }}</small>
					<small v-if="rule.tags?.length">{{ rule.labels?.join(', ') || t('filing', 'Tag unavailable') }}</small>
				</div>
				<NcCheckboxRadioSwitch type="switch" :model-value="rule.enabled" :disabled="working" :aria-label="t('filing', 'Rule enabled')" :title="t('filing', 'Rule enabled')" @update:model-value="toggleRule(rule, $event)" />
				<NcButton variant="tertiary" :disabled="working || !watch.path" :aria-label="t('filing', 'Edit rule')" :title="t('filing', 'Edit rule')" @click="editing = { rule }">
					<template #icon><Icon :path="mdiPencilOutline" /></template>
				</NcButton>
				<NcButton variant="tertiary" :disabled="working" :aria-label="t('filing', 'Remove rule')" :title="t('filing', 'Remove rule')" @click="removing = rule.generation">
					<template #icon><Icon :path="mdiDeleteOutline" /></template>
				</NcButton>
				<div v-if="removing === rule.generation" class="bar removal">
					{{ t('filing', 'Remove this rule? Filed documents will stay in place.') }}
					<NcButton :disabled="working" @click="removing = ''">{{ t('filing', 'Cancel') }}</NcButton>
					<NcButton variant="error" :disabled="working" @click="setRule(rule.generation)">{{ t('filing', 'Remove') }}</NcButton>
				</div>
			</article>
		</section>
	</div>
	<p v-if="serviceError" role="alert">{{ serviceError }}</p>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch as observe } from 'vue'
import { t } from '@nextcloud/l10n'
import { mdiArrowLeft, mdiClose, mdiDeleteOutline, mdiFileDocumentOutline, mdiFolderOpenOutline, mdiLightbulbOutline, mdiPencilOutline, mdiPlus } from '@mdi/js'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSelectTags from '@nextcloud/vue/components/NcSelectTags'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { FilePickerClosed } from '@nextcloud/dialogs'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import Icon from './Icon.vue'
import Suggestions from './Suggestions.vue'
import { api } from './api'
import { folderPath } from './destinations.js'
import { metadata, validName } from './filing.js'
import { candidates, draftRule, evaluate, validCondition, validPattern } from './rules.js'
import { run } from './tasks'

type Row = { current: string, basename: string, id: string, etag: string }
type Condition = { field: 'name' | 'text', op: 'starts' | 'contains' | 'excludes', value: string }
export type Rule = { conditions: Condition[], match: 'all' | 'any', priority: number, enabled: boolean, grouping?: string, tags?: number[], labels?: string[] | null, pattern?: string, destination: string | null, generation: string }
type Watch = { rules: Rule[], id: number, path: string }
// Opening the editor with a row prefills a rule from that document.
export type Editing = { rule?: Rule, row?: Row, destination?: string }

const props = defineProps<{ watch: Watch, hasText: boolean, pick: () => Promise<string> }>()
const emit = defineEmits<{ simulate: [], close: [] }>()
const watches = defineModel<object[]>('watches', { required: true })
const editing = defineModel<Editing>('editing')
const working = defineModel<boolean>('working', { required: true })
const serviceError = defineModel<string>('error', { required: true })

const removing = ref('')
const suggesting = ref(false)
// Vue escapes these texts already.
const plain = { escape: false, sanitize: false }
// The names a new rule would match.
const rows = ref<Row[]>([])
onMounted(async () => {
	rows.value = (await api('inbox', { path: props.watch.path, limit: 500 }).catch(() => ({ documents: [] }))).documents
})
const replacing = ref('')
const kinds = [
	{ id: 'name starts', label: t('filing', 'File name starts with') },
	{ id: 'name contains', label: t('filing', 'File name contains') },
	{ id: 'text contains', label: t('filing', 'Text contains') },
	{ id: 'name excludes', label: t('filing', 'File name does not contain') },
	{ id: 'text excludes', label: t('filing', 'Text does not contain') },
]
function valueLabel(kind: string) {
	if (kind.endsWith('starts')) return t('filing', 'Beginning of the name (case sensitive)')
	return kind.endsWith('excludes') ? t('filing', 'None of these words (1–4)') : t('filing', 'All these words (1–4)')
}
let keys = 0
const newCondition = (id: string, value = '') => ({ key: keys++, kind: kinds.find(kind => kind.id === id)!, value })
const conditions = ref([newCondition('name starts')])
const matchOptions = [
	{ id: 'all', label: t('filing', 'All conditions') },
	{ id: 'any', label: t('filing', 'Any condition') },
]
const match = ref(matchOptions[0])
const priority = ref<number | string>(5)
const draft = computed(() => ({
	match: match.value.id,
	conditions: conditions.value.map(({ kind, value }) => {
		const [field, op] = kind.id.split(' ')
		return { field, op, value } as Condition
	}),
}))
const included = computed(() => draft.value.conditions.filter(({ op }) => op !== 'excludes'))
const wordRule = computed(() => draft.value.conditions.some(({ op }) => op !== 'starts'))
const contentRule = computed(() => draft.value.conditions.some(({ field }) => field === 'text'))
const reading = computed(() => contentRule.value && !!extracted.value)
const prefix = computed(() => conditions.value.length === 1 && !wordRule.value ? conditions.value[0].value : '')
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
const proposed = computed(() => {
	if (!validPattern(pattern.value)) return ''
	const format = pattern.value
	const stem = format.replaceAll('{date}', fields.value.date || '{date}').replaceAll('{number}', fields.value.number || '{number}')
	const name = stem + example.value.slice(example.value.lastIndexOf('.'))
	return !stem.includes('{') && validName(example.value, name) ? name : ''
})

const suggested = (source: string, content = false) => candidates(source, content).slice(0, 2).join(' ')
async function toggleContent() {
	if (!sample.value) return
	working.value = true
	serviceError.value = ''
	try {
		if (reading.value) {
			group.value = groups[0]
			pattern.value = ''
			conditions.value = [newCondition('name contains', suggested(example.value))]
			return
		}
		if (!extracted.value) {
			const result = await api('extract', { fileId: Number(sample.value.id), revision: sample.value.etag })
			extracted.value = result.text
			fields.value = result.fields
			usedOcr.value = result.ocr
		}
		if (conditions.value.length === 1) {
			conditions.value = [newCondition('text contains', suggested(extracted.value, true))]
		} else if (!contentRule.value) {
			conditions.value.push(newCondition('text contains', suggested(extracted.value, true)))
		}
	} catch {
		serviceError.value = t('filing', 'Could not read this document. Check local OCR tools and try a clear scan. Rules need readable text on every page and at most 6 pages. PDFs can have 50 MB, images 10 MB.')
	} finally {
		working.value = false
	}
}
const validPriority = computed(() => /^[1-9]$/.test(String(priority.value)))
const validDraft = computed(() => included.value.length > 0 && draft.value.conditions.every(validCondition)
	&& (!example.value || evaluate(draft.value, example.value, extracted.value) === true))
const matching = (rule: Pick<Rule, 'conditions' | 'match'>, row: Row) => evaluate(rule, row.basename, row.id === sample.value?.id ? extracted.value : '') === true
const previewMatches = computed(() => draft.value.conditions.every(validCondition)
	? rows.value.filter(row => matching(draft.value, row)) : [])
const overlap = computed(() => previewMatches.value.some(row => props.watch.rules.some(rule => rule.generation !== replacing.value
	&& rule.enabled && rule.priority >= Number(priority.value) && matching(rule, row))))
const overlapMessage = t('filing', 'A rule with the same or higher priority also matches. Tied documents stay in the Inbox.')

const suggestable = computed(() => conditions.value.find(({ kind }) => kind.id === (reading.value ? 'text contains' : 'name contains')))
async function generateRule() {
	working.value = true
	serviceError.value = ''
	try {
		suggestable.value!.value = (await draftRule(reading.value ? extracted.value.slice(0, 2000) : example.value, run, reading.value)).join(' ')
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
	conditions.value = row ? [newCondition('name contains', suggested(row.basename))]
		: rule?.conditions.map(({ field, op, value }) => newCondition(field + ' ' + op, value)) ?? [newCondition('name starts')]
	match.value = matchOptions[rule?.match === 'any' ? 1 : 0]
	priority.value = rule?.priority ?? 5
	tags.value = rule?.labels === null ? [] : [...(rule?.tags ?? [])]
	group.value = groups.find(item => item.id === rule?.grouping) ?? groups[0]
	pattern.value = rule?.pattern ?? ''
	sample.value = row
	fields.value = {}
	extracted.value = ''
	example.value = row?.basename ?? ''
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

async function setRule(remove = '') {
	working.value = true
	try {
		const target = !remove ? Number((await getClient().stat(getRootPath() + targetPath.value, metadata)).data.props.fileid) : 0
		await api('rule', { id: props.watch.id, replace: remove ? '' : replacing.value, ...draft.value, priority: Number(priority.value), target, tags: tags.value, grouping: contentRule.value ? group.value.id : '', pattern: contentRule.value ? pattern.value : '', remove })
		closeEditor()
		watches.value = await api('watches')
		serviceError.value = ''
	} catch {
		serviceError.value = t('filing', 'Check the destination and matching conditions. Each inbox accepts up to ten distinct rules.')
	} finally {
		working.value = false
	}
}

async function toggleRule(rule: Rule, enabled: boolean) {
	working.value = true
	serviceError.value = ''
	rule.enabled = enabled
	try {
		await api('toggle', { id: props.watch.id, generation: rule.generation, enabled })
	} catch {
		rule.enabled = !enabled
		serviceError.value = t('filing', 'Could not switch this rule. It may have changed in another session.')
	}
	try {
		watches.value = await api('watches')
	} catch {
		serviceError.value = t('filing', 'Could not refresh watched folders.')
	} finally {
		working.value = false
	}
}
</script>

<style scoped>
.naming { display: grid; gap: 5px; margin-block: 12px; overflow-wrap: anywhere; }
.excerpt { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 120px; overflow: auto; padding: 12px; background: var(--color-main-background); border-radius: 8px; }
.rule-list { margin-bottom: 32px; }
.rule-list .event { display: grid; grid-template-columns: auto minmax(0, 1fr) minmax(0, 1.4fr) auto auto auto; gap: 8px; }
.rule-list .event > div:first-of-type { min-width: 0; }
.removal { grid-column: 1 / -1; justify-content: flex-end; }
@media (max-width: 740px) {
	.rule-list .event { grid-template-columns: auto minmax(0, 1fr) auto auto auto; gap: 4px; }
	.rule-list .event > div:nth-of-type(2) { grid-column: 2 / -1; grid-row: 2; }
}
.rule-list .off > :is(svg, div) { opacity: .6; }
.rule { display: grid; gap: 10px; padding: 18px; border-radius: 12px; background: var(--color-background-dark); }
.condition { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr) var(--default-clickable-area); align-items: end; gap: 8px; }
.condition :deep(.v-select), .routing :deep(.v-select), .match { min-width: 0; margin: 0; }
@media (max-width: 740px) {
	.condition { grid-template-columns: minmax(0, 1fr) var(--default-clickable-area); }
	.condition > :nth-child(2) { grid-column: 1; grid-row: 2; }
}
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
.routing { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr)); align-items: end; gap: 12px; margin-block: 12px; }
</style>
