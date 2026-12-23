<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="suggestions">
		<div class="head">
			<h4>{{ t('filing', 'Suggested rules') }}</h4>
			<NcButton variant="tertiary" :aria-label="t('filing', 'Close suggestions')" :title="t('filing', 'Close suggestions')" @click="emit('close')">
				<template #icon><Icon :path="mdiClose" /></template>
			</NcButton>
		</div>
		<p role="status">{{ status }}</p>
		<article v-for="item in visible" :key="item.key">
			<div>
				<b>{{ reason(item) }}</b>
				<span>{{ summary(item) }}</span>
				<small>{{ t('filing', 'Checked against your library: matches {count} documents in this folder.', { count: item.matched }) }}</small>
				<small v-if="item.wrong" class="weak">{{ t('filing', 'Would also match {count} filed elsewhere: {names}', { count: item.wrong, names: item.names.join(', ') + (item.wrong > item.names.length ? ', …' : '') }, undefined, plain) }}</small>
				<small v-if="item.limited">{{ t('filing', 'Only the 50 most recent possible matches were checked.') }}</small>
				<small v-if="item.dated < item.filed" class="weak">{{ t('filing', 'The document date fits the subfolder for {count} of {total}. Documents without a single date stay in Review.', { count: item.dated, total: item.filed }) }}</small>
				<small v-if="item.refined">{{ t('filing', 'Words suggested by AI and checked against your library.') }}</small>
			</div>
			<div class="actions">
				<NcButton :disabled="disabled || busy === item.key" @click="review(item)">{{ t('filing', 'Review rule') }}</NcButton>
				<NcButton v-if="hasText" variant="tertiary" :disabled="disabled || !!busy" :aria-label="t('filing', 'Improve with AI')" :title="t('filing', 'Improve with AI')" @click="asking = item.key">
					<template #icon><Icon :path="mdiCreationOutline" /></template>
				</NcButton>
				<NcButton variant="tertiary" :disabled="busy === item.key" :aria-label="t('filing', 'Dismiss suggestion')" :title="t('filing', 'Dismiss suggestion')" @click="dismiss(item)">
					<template #icon><Icon :path="mdiEyeOffOutline" /></template>
				</NcButton>
			</div>
			<div v-if="asking === item.key" class="confirm">
				<p>{{ disclosure(item) }}</p>
				<NcButton :disabled="!!busy" @click="asking = ''">{{ t('filing', 'Cancel') }}</NcButton>
				<NcButton variant="primary" :disabled="!!busy" @click="improve(item)">{{ t('filing', 'Send to AI') }}</NcButton>
			</div>
			<p v-if="notes[item.key]" role="status" class="note">{{ notes[item.key] }}</p>
		</article>
	</div>
</template>
<script lang="ts">
import { ref } from 'vue'
// Kept until the page is reloaded.
const dismissed = ref<string[]>([])
</script>
<script setup lang="ts">
import { computed, watch as observe } from 'vue'
import { t } from '@nextcloud/l10n'
import { mdiClose, mdiCreationOutline, mdiEyeOffOutline } from '@mdi/js'
import NcButton from '@nextcloud/vue/components/NcButton'
import Icon from './Icon.vue'
import { api } from './api'
import { excerptLength, refine } from './suggestions.js'
import { run } from './tasks'
import type { Rule } from './Rules.vue'

type Suggestion = Pick<Rule, 'conditions'> & { key: string, sender: string, kind: string, destination: string, grouping: string, pattern: string,
	filed: number, total: number, recent: boolean, dated: number, matched: number, wrong: number, limited: boolean, names: string[], examples: number[], others: number[], refined?: boolean }

const props = defineProps<{ watch: { id: number, rules: Rule[] }, hasText: boolean, disabled: boolean }>()
const emit = defineEmits<{ review: [rule: Rule], close: [] }>()
// Vue escapes these texts already. Doing it twice shows "&amp;" in senders and file names.
const plain = { escape: false, sanitize: false }
const suggestions = ref<Suggestion[]>([])
const state = ref('loading')
const asking = ref('')
const busy = ref('')
const notes = ref<Record<string, string>>({})
const visible = computed(() => suggestions.value.filter(({ key }) => !dismissed.value.includes(key)))
const status = computed(() => {
	if (visible.value.length) return t('filing', 'Learned from where your documents are. Nothing changes until you review and save a rule.')
	return {
		loading: t('filing', 'Comparing your documents …'),
		library: t('filing', 'Suggestions are learned from your library. Add folders in Documents → Library settings first.'),
		few: t('filing', 'Not enough documents yet. Filing needs at least five readable documents from the same sender in your library.'),
		error: t('filing', 'Could not look for suggestions. Try again in a minute.'),
	}[state.value] ?? t('filing', 'No further suggestions. Filing looks for senders whose documents are nearly always in the same folder and have no rule yet.')
})

function reason({ sender, kind, filed, total, recent, destination }: Suggestion) {
	const values = { filed, total, sender: kind ? sender + ' (' + kind + ')' : sender, folder: destination }
	return recent ? t('filing', '{filed} of the {total} most recent documents from {sender} are in {folder}', values, undefined, plain)
		: t('filing', '{filed} of {total} documents from {sender} are in {folder}', values, undefined, plain)
}
function summary({ conditions, destination, grouping, pattern }: Suggestion) {
	const path = destination.replace(/\/$/, '') + (grouping === 'month' ? '/YYYY/MM' : grouping ? '/YYYY' : '')
	return [...conditions.map(({ op, value }) => op === 'excludes'
		? t('filing', 'Text does not contain {words}', { words: value.replaceAll(' ', ', ') })
		: t('filing', 'Text contains {words}', { words: value.replaceAll(' ', ' + ') })), pattern].filter(Boolean).join(' · ') + ' → ' + path
}
function disclosure({ examples, others }: Suggestion) {
	const values = { characters: excerptLength.toLocaleString(), examples: examples.length, others: others.length, total: examples.length + others.length }
	return others.length
		? t('filing', 'This sends the names and first {characters} characters of {total} documents to your AI provider: {examples} from this group and {others} matched by mistake.', values)
		: t('filing', 'This sends the names and first {characters} characters of {total} documents from this group to your AI provider.', values)
}

async function load() {
	state.value = 'loading'
	suggestions.value = []
	asking.value = ''
	notes.value = {}
	try {
		const result = await api('suggestions', { id: props.watch.id, skip: dismissed.value })
		suggestions.value = result.suggestions
		state.value = result.state
	} catch {
		state.value = 'error'
	}
}
// The inbox refreshes its rules regularly. Only a changed rule makes the suggestions outdated.
observe(() => props.watch.rules.map(({ generation }) => generation).join(), load, { immediate: true })

function dismiss({ key }: Suggestion) {
	dismissed.value.push(key)
	// The server returns a few at a time, so there may be more.
	if (!visible.value.length) load()
}
function review({ conditions, destination, grouping, pattern }: Suggestion) {
	emit('review', { conditions, match: 'all', priority: 5, enabled: true, destination, grouping, pattern, generation: '' })
}

async function improve(item: Suggestion) {
	busy.value = item.key
	asking.value = ''
	notes.value[item.key] = t('filing', 'Waiting for your AI provider …')
	try {
		// The library checks access again for every document.
		const read = async (ids: number[]) => (await Promise.all(ids.map(id => api('library', { action: 'detail', id }))))
			.flatMap(({ documents }) => documents.map((doc: { path: string, text: string }) => ({ name: doc.path.split('/').pop(), text: doc.text })))
		const draft = await refine(await read(item.examples), await read(item.others), run)
		const { suggestion } = await api('suggestions/check', { id: props.watch.id, sender: item.sender, kind: item.kind, ...draft })
		if (!suggestion || suggestion.wrong > item.wrong) throw Error('Weaker rule')
		// Rules may have changed while waiting.
		suggestions.value = suggestions.value.map(old => old === item ? { ...suggestion, refined: true } : old)
		notes.value[item.key] = ''
	} catch {
		notes.value[item.key] = t('filing', 'No better rule from AI. This suggestion is unchanged.')
	} finally {
		busy.value = ''
	}
}
</script>
<style scoped>
.suggestions { margin-block: 12px; padding: 12px 18px; border-radius: 12px; background: var(--color-background-dark); }
.head { display: flex; align-items: center; justify-content: space-between; }
h4, p { margin: 0; }
article { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 8px 12px; padding-block: 12px; border-top: 1px solid var(--color-border); overflow-wrap: anywhere; }
article:first-of-type { margin-top: 12px; }
article > div:first-child > * { display: block; }
small { font-size: 13px; color: var(--color-text-maxcontrast); }
.weak { color: var(--color-text-error); }
.actions, .confirm { display: flex; align-items: center; justify-content: flex-end; gap: 4px; }
.confirm, .note { grid-column: 1 / -1; }
.confirm { gap: 10px; }
.confirm > button { flex-shrink: 0; }
.confirm p { margin-inline-end: auto; }
@media (max-width: 740px) {
	article { grid-template-columns: minmax(0, 1fr); }
	.confirm { flex-wrap: wrap; }
}
</style>
