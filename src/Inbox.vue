<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div @keydown.enter.capture="$event.repeat && $event.preventDefault()">
		<template v-if="opened">
			<div class="bar">
				<NcButton variant="tertiary" :aria-label="t('filing', 'Back to Inbox')" :title="t('filing', 'Back to Inbox')" :disabled="working" @click="show()"><template #icon><Icon :path="mdiArrowLeft" /></template></NcButton>
				<span class="position">{{ t('filing', '{index} of {total}', { index: position + 1, total: rows.length }) }}</span>
				<NcButton variant="tertiary" :aria-label="t('filing', 'Previous')" :title="t('filing', 'Previous')" :disabled="working || position === 0" @click="show(rows[position - 1])"><template #icon><Icon :path="mdiChevronLeft" /></template></NcButton>
				<NcButton variant="tertiary" :aria-label="t('filing', 'Next')" :title="t('filing', 'Next')" :disabled="working || position + 1 >= rows.length" @click="show(rows[position + 1])"><template #icon><Icon :path="mdiChevronRight" /></template></NcButton>
			</div>
			<div class="review">
				<DocumentPreview :key="opened.current + opened.etag" :path="'/' + opened.current" :name="opened.basename" :id="opened.id" :etag="opened.etag" />
				<form class="panel" @submit.prevent="fileRows([opened])">
					<div>
						<NcTextField v-model="opened.suggested" :disabled="working" :label="t('filing', 'Name')" :error="!!nameProblem" :helper-text="nameProblem" @update:model-value="opened.conflict = false; opened.touched = true" />
						<small v-if="opened.suggested !== opened.basename">{{ t('filing', 'was {name}', { name: opened.basename }, undefined, plain) }}</small>
						<small v-if="opened.ai && !opened.touched">{{ [t('filing', 'Suggested by AI'), categories[opened.category!]].filter(Boolean).join(' · ') }}</small>
					</div>
					<div>
						<b id="filing-folder">{{ t('filing', 'Folder') }}</b>
						<small role="status">{{ hint(opened) }}</small>
						<div v-if="located(opened) && choices(opened).length" role="radiogroup" aria-labelledby="filing-folder" class="choices">
							<label v-for="option in choices(opened)" :key="option.path" class="choice">
								<input type="radio" name="filing-folder" :checked="option.path === suggestedFolder(opened)" :disabled="working" @change="opened.destination = option.path">
								<span>
									{{ option.path }}
									<span v-if="option.new" class="new">{{ t('filing', 'New') }}</span>
									<small>{{ reason(option, opened) }}</small>
								</span>
							</label>
						</div>
						<NcButton :disabled="working" @click="chooseFolder(opened)">{{ t('filing', 'Other folder …') }}</NcButton>
					</div>
					<div class="actions">
						<NcButton variant="primary" type="submit" :disabled="working || resting || !located(opened) || !applicable(opened)">{{ t('filing', 'File') }}</NcButton>
						<NcActions :disabled="working" :aria-label="t('filing', 'More actions')">
							<NcActionButton v-if="watchOf(opened)" close-after-click @click="emit('rule', watchOf(opened)!, opened, fresh(opened) ? '' : suggestedFolder(opened) ?? '')">
								<template #icon><NcIconSvgWrapper :path="mdiTune" /></template>
								{{ t('filing', 'Create rule') }}
							</NcActionButton>
							<NcActionButton v-if="target(opened) !== parent(opened)" close-after-click @click="opened.destination = parent(opened)">
								<template #icon><NcIconSvgWrapper :path="mdiFolderOutline" /></template>
								{{ t('filing', 'Keep in this folder') }}
							</NcActionButton>
							<NcActionButton v-if="hasText" close-after-click :name="t('filing', 'Suggest again with AI')" @click="analyse(opened)">
								<template #icon><NcIconSvgWrapper :path="mdiCreationOutline" /></template>
								{{ hasOcr ? t('filing', 'Sends this document and the names of folders that may fit to your OCR and AI providers.') : t('filing', 'Sends the file name and the names of folders that may fit to your AI provider.') }}
							</NcActionButton>
							<NcActionLink :href="generateUrl('/f/{id}', { id: opened.id })" target="_blank">
								<template #icon><NcIconSvgWrapper :path="mdiOpenInNew" /></template>
								{{ t('filing', 'Open original') }}
							</NcActionLink>
						</NcActions>
					</div>
					<p v-if="opened.problem" role="alert">{{ opened.problem }}</p>
					<p v-else-if="message" role="status">{{ message }}</p>
				</form>
			</div>
		</template>
		<template v-else>
			<div class="bar">
				<NcButton v-if="path" variant="tertiary" :aria-label="t('filing', 'Show all watched folders')" :title="t('filing', 'Show all watched folders')" :disabled="working" @click="emit('leave')"><template #icon><Icon :path="mdiArrowLeft" /></template></NcButton>
				<NcCheckboxRadioSwitch v-if="able.length" class="all" :model-value="selected.length === able.length" :indeterminate="selected.length > 0 && selected.length < able.length" :disabled="working"
					:aria-label="t('filing', 'Select all with a folder')" :title="t('filing', 'Select all with a folder')" @update:model-value="able.forEach(row => { row.checked = $event })" />
				<h2>{{ path || t('filing', 'Inbox') }}</h2>
				<template v-if="progress">
					<span role="status">{{ t('filing', 'Filing {current} of {total} …', progress) }}</span>
					<NcButton @click="stop = true">{{ t('filing', 'Stop') }}</NcButton>
				</template>
				<NcButton v-else-if="selected.length" variant="primary" :disabled="working || resting" @click="fileRows(selected)">{{ n('filing', 'File %n document', 'File %n documents', selected.length) }}</NcButton>
				<small v-else-if="rows.length">{{ n('filing', '%n document waiting', '%n documents waiting', total) }}</small>
				<NcButton v-if="path && loaded && !failed && !watches.some(watch => watch.path === path)" :disabled="working" @click="emit('watch', path)">{{ t('filing', 'Watch folder') }}</NcButton>
			</div>
			<p v-if="mail" role="alert">
				{{ t('filing', 'Import from Mail needs your attention.') }}
				<NcButton variant="tertiary" @click="emit('settings')">{{ t('filing', 'Open Settings') }}</NcButton>
			</p>
			<p v-if="failed" role="alert">{{ path ? t('filing', 'Could not read this folder. Check your access and try again.') : t('filing', 'Could not load the Inbox. It is tried again automatically.') }}</p>
			<ul v-if="rows.length">
				<li v-for="row in rows" :key="row.id" class="row">
					<NcCheckboxRadioSwitch v-model="row.checked" :disabled="working || !located(row) || !ready(row)" :aria-label="t('filing', 'Select {name}', { name: row.suggested }, undefined, plain)" />
					<button class="open" :disabled="working" @click="show(row)">
						<b>{{ row.suggested }}</b>
						<small>{{ line(row) }}</small>
						<strong v-if="row.problem" role="alert">{{ row.problem }}</strong>
					</button>
					<NcButton v-if="located(row) && ready(row)" class="act" :disabled="working || resting" :aria-label="t('filing', 'File {name}', { name: row.suggested }, undefined, plain)" @click="fileRows([row])">{{ t('filing', 'File') }}</NcButton>
					<NcButton v-else class="act" variant="tertiary" :disabled="working" :aria-label="t('filing', 'Review {name}', { name: row.suggested }, undefined, plain)" @click="show(row)">{{ t('filing', 'Review') }}</NcButton>
				</li>
			</ul>
			<p v-else-if="!loaded" role="status">{{ t('filing', 'Loading …') }}</p>
			<NcEmptyContent v-else-if="!failed && !path && !watches.length" :name="t('filing', 'Choose a folder to start')" :description="t('filing', 'Filing suggests a name and a folder for every PDF and image in it. Nothing changes until you file a document.')">
				<template #icon><Icon :path="mdiInboxOutline" /></template>
				<template #action><NcButton variant="primary" :disabled="working" @click="emit('watch')">{{ t('filing', 'Add folder') }}</NcButton></template>
			</NcEmptyContent>
			<NcEmptyContent v-else-if="!failed" :name="t('filing', 'All done')" :description="path ? t('filing', 'No documents are waiting in this folder.') : t('filing', 'New files from your watched folders appear here.')">
				<template #icon><Icon :path="mdiCheckCircleOutline" /></template>
			</NcEmptyContent>
			<NcButton v-if="total > rows.length && limit < 500" class="more" :disabled="working" @click="limit += 50; load()">{{ t('filing', 'Show more') }}</NcButton>
			<p v-else-if="total > rows.length && rows.length">{{ t('filing', 'These are the newest {count} documents. The others appear once these are filed.', { count: rows.length }) }}</p>
		</template>
	</div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch as observe } from 'vue'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { FilePickerClosed, showUndo, showWarning } from '@nextcloud/dialogs'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { mdiArrowLeft, mdiCheckCircleOutline, mdiChevronLeft, mdiChevronRight, mdiCreationOutline, mdiFolderOutline, mdiInboxOutline, mdiOpenInNew, mdiTune } from '@mdi/js'
import DocumentPreview from './DocumentPreview.vue'
import Icon from './Icon.vue'
import { mergeRows } from './activity.js'
import { api } from './api'
import { folderPath, parent } from './destinations.js'
import { applyProposals, classify, metadata, sameRevision, validName } from './filing.js'
import { applicable, choices, following, fresh, ready, suggestedFolder, target, toRows } from './inbox.js'
import { move, problem } from './move'
import { run } from './tasks'
import type { Watch } from './Settings.vue'

type Option = { path: string, reason: 'sender' | 'name' | 'ai' | 'picked', new?: boolean, sender?: string, amount?: number, total?: number, words?: string[] }
type Place = { path: string | null, reason: string, options: Option[] }
export type Row = { id: string, current: string, basename: string, etag: string, suggested: string, conflict: boolean, category?: string,
	/** Whether AI set the name, and whether the user changed it. */
	ai?: boolean, touched?: boolean,
	/** Folders from AI, not checked yet, and whether its answer is still missing. */
	folders?: string[], waiting?: boolean,
	/** The folder picked by the user, and the one Filing found for the state in "asked". */
	destination?: string, place?: Place, asked?: string,
	checked?: boolean, problem?: string }

const props = defineProps<{ watches: Watch[], path: string, visible: boolean, hasText: boolean, hasOcr: boolean, pick: () => Promise<string> }>()
const emit = defineEmits<{ rule: [watch: Watch, row: Row, destination: string], watch: [path?: string], settings: [], leave: [] }>()
const working = defineModel<boolean>('working', { required: true })
const total = defineModel<number>('total', { required: true })

// Vue escapes these texts already.
const plain = { escape: false, sanitize: false }
const categories: Record<string, string> = {
	invoice: t('filing', 'Invoice'), receipt: t('filing', 'Receipt'), contract: t('filing', 'Contract'),
	insurance: t('filing', 'Insurance'), letter: t('filing', 'Letter'), other: t('filing', 'Other'),
}
const rows = ref<Row[]>([])
const limit = ref(50)
const loaded = ref(false)
const failed = ref(false)
const message = ref('')
const progress = ref<{ current: number, total: number }>()
let stop = false
// Another document moved under the pointer, so a second click must not file it.
const resting = ref(false)
let rest: ReturnType<typeof setTimeout>
function pause() {
	resting.value = true
	clearTimeout(rest)
	rest = setTimeout(() => { resting.value = false }, 1000)
}

const openedId = ref('')
const position = computed(() => rows.value.findIndex(row => row.id === openedId.value))
const opened = computed(() => rows.value[position.value])
const able = computed(() => rows.value.filter(row => located(row) && ready(row)))
const selected = computed(() => able.value.filter(row => row.checked))
const mail = computed(() => props.watches.some(watch => watch.mailFailure === 'failed' || watch.mailUnavailable))
const watchOf = (row: Row) => props.watches.find(watch => watch.path === parent(row))
const nameProblem = computed(() => {
	if (!validName(opened.value.basename, opened.value.suggested)) return t('filing', 'Use a valid name and keep the original extension.')
	return opened.value.conflict && target(opened.value) === parent(opened.value) ? t('filing', 'This name is taken in the folder.') : ''
})

function show(row?: Row) {
	openedId.value = row?.id ?? ''
	message.value = ''
}

let proposals: object[] = []
// What the user looks at or has ticked does not change under their hands.
const suggest = () => applyProposals(rows.value, proposals, (row: Row) => row.id === openedId.value || row.checked)
observe([openedId, () => rows.value.filter(row => row.checked).length], suggest)

let loading = false
let again = false
/** Reads the list again. Drafts of unchanged documents stay. */
async function load() {
	if (loading || working.value) {
		again = true
		return
	}
	loading = true
	const path = props.path
	try {
		const data = await api('inbox', { limit: limit.value, path })
		// Something was filed, or another folder opened, since the request started.
		if (working.value || again || path !== props.path) again = true
		else {
			const before = rows.value.map(row => row.id).join()
			rows.value = mergeRows(rows.value, toRows(data.documents))
			if (before && before !== rows.value.map(row => row.id).join()) pause()
			total.value = data.total
			proposals = data.proposals
			suggest()
			failed.value = false
			loaded.value = true
			if (openedId.value && !opened.value) {
				show()
				showWarning(t('filing', 'This document is no longer in the Inbox.'))
			}
		}
	} catch {
		failed.value = true
		loaded.value = true
	} finally {
		loading = false
	}
	if (again && !working.value) {
		again = false
		return load()
	}
	locate()
}
async function finished() {
	working.value = false
	// The parent holds this value, it is only visible here after the next update.
	await nextTick()
	if (again) {
		again = false
		load()
	}
}

// Not the name, so the folder does not change while the user types.
const revision = (row: Row) => row.etag + '/' + (row.category ?? '') + '/' + (row.folders ?? []).join('|')
const located = (row: Row) => row.destination !== undefined || row.asked === revision(row)
let locating = false
/** Looks up folders for everything shown, some documents at a time. */
async function locate() {
	if (locating) return
	locating = true
	for (;;) {
		const batch = rows.value.filter(row => row.asked !== revision(row)).slice(0, 25)
		if (!batch.length) break
		const asked = batch.map(revision)
		const found: ({ id: string } & Place)[] = await api('destinations', { files: batch.map(row => ({ id: Number(row.id), name: row.suggested, category: row.category ?? '', folders: row.folders ?? [] })) }).catch(() => [])
		batch.forEach((row, i) => {
			row.place = found.find(({ id }) => id === row.id) ?? { path: null, reason: 'error', options: [] }
			row.asked = asked[i]
		})
	}
	locating = false
}
observe(() => rows.value.map(row => revision(row) + (row.asked === undefined)).join(), locate)

function reason({ reason, sender, amount, total, words, new: added }: Option, row: Row) {
	switch (reason) {
	case 'ai': return added ? t('filing', 'Suggested by AI. Created when you file.') : t('filing', 'Suggested by AI')
	case 'picked': return row.destination === parent(row) ? t('filing', 'Stays in this folder') : t('filing', 'Picked by you')
	case 'sender': return sender
		? t('filing', '{amount} of {total} documents from {sender} are here', { amount: amount!, total: total!, sender }, undefined, plain)
		: t('filing', '{amount} of {total} documents from similar senders are here', { amount: amount!, total: total! })
	case 'name': return t('filing', 'The folder name matches: {words}', { words: words!.map(word => categories[word] ?? word).join(', ') }, undefined, plain)
	}
}
/** What happens without a folder. */
function hint(row: Row) {
	if (!located(row)) return t('filing', 'Looking for a matching folder …')
	if (suggestedFolder(row) !== undefined) return ''
	const stays = t('filing', 'Stays in {folder}.', { folder: parent(row) }, undefined, plain) + ' '
	if (row.place!.reason === 'here') return stays + t('filing', 'Similar documents are already here.')
	if (row.place!.options.length) return stays + t('filing', 'Pick a folder to move it.')
	if (row.waiting) return stays + t('filing', 'Waiting for AI')
	switch (row.place!.reason) {
	case 'library': return stays + t('filing', 'Add your archive folders in Settings to get folder suggestions.')
	case 'error': return stays + t('filing', 'Could not look for a folder.')
	}
	return stays + t('filing', 'No matching folder found.')
}
function status(row: Row) {
	if (!located(row)) return t('filing', 'Looking for a matching folder …')
	if (suggestedFolder(row) !== undefined) return (fresh(row) ? t('filing', 'New folder') + ' ' : '→ ') + target(row)
	const { reason, options } = row.place!
	if (reason === 'here') return t('filing', 'Similar documents are already here.')
	if (options.length === 1 && options[0].new) return t('filing', 'New folder {folder}?', { folder: options[0].path }, undefined, plain)
	if (options.length) return n('filing', '%n folder fits', '%n folders fit', options.length)
	return row.waiting ? t('filing', 'Waiting for AI') : t('filing', 'Needs a folder')
}
function line(row: Row) {
	return [
		status(row),
		row.suggested !== row.basename && t('filing', 'was {name}', { name: row.basename }, undefined, plain),
		!props.path && (parent(row).split('/').pop() || '/'),
		row.ai && !row.touched && t('filing', 'Suggested by AI'),
	].filter(Boolean).join(' · ')
}

async function chooseFolder(row: Row) {
	try {
		row.destination = folderPath(await props.pick())
	} catch (error) {
		if (!(error instanceof FilePickerClosed)) message.value = t('filing', 'Could not select the folder.')
	}
}

type Filed = { before: Row, event: number, row: { id: string, current: string, basename: string, etag: string } }
let toast: { hideToast(): void } | undefined
async function fileRows(list: Row[]) {
	if (working.value) return
	working.value = true
	stop = false
	message.value = ''
	toast?.hideToast()
	const filed: Filed[] = []
	let missed = 0
	let unverified = 0
	const at = rows.value.indexOf(list[0])
	const reviewing = Boolean(openedId.value)
	for (const [i, row] of [...list].entries()) {
		if (stop) break
		if (list.length > 1) progress.value = { current: i + 1, total: list.length }
		const before = { ...row, checked: false, problem: undefined }
		try {
			const result = await move(before, row.suggested, target(row), 0, fresh(row))
			if (result.verified) filed.push({ before, ...result })
			else unverified++
			rows.value = rows.value.filter(({ id }) => id !== row.id)
			total.value--
		} catch (error) {
			row.problem = problem(error)
			row.checked = false
			missed++
		}
	}
	progress.value = undefined
	pause()
	if (reviewing && !missed) show(following(rows.value, at))
	// Folders that were new exist now.
	for (const row of rows.value) {
		if (row.place?.options.some(option => option.new && filed.some(({ row: { current } }) => ('/' + current).startsWith(option.path + '/')))) row.asked = undefined
	}
	if (filed.length) {
		const [{ before, row }] = filed
		const text = filed.length > 1 ? n('filing', '%n document filed', '%n documents filed', filed.length)
			: parent(row) === parent(before) ? t('filing', 'Renamed to {name}', { name: row.basename }, undefined, plain) : t('filing', 'Filed to {folder}', { folder: parent(row) }, undefined, plain)
		toast = showUndo(text, () => undo(filed))
	}
	if (missed && list.length > 1) showWarning(n('filing', '%n document was not filed.', '%n documents were not filed.', missed))
	if (unverified) showWarning(t('filing', 'A file changed while it was filed. Check it in History.'))
	// The list may hold outdated documents, or there are more on the server.
	again ||= missed + unverified > 0 || !rows.value.length
	await finished()
	if (!reviewing) {
		// Not on its File button, so a key that is still pressed files nothing.
		document.querySelectorAll<HTMLElement>('.filing .row .open')[Math.min(at, rows.value.length - 1)]?.focus()
	}
}
/** The last one first, so every name is free again. Documents return with the name and folder they had in the list. */
async function undo(filed: Filed[]) {
	if (working.value) {
		showWarning(t('filing', 'Filing is busy. Undo this in History.'))
		return
	}
	working.value = true
	let missed = 0
	for (const { before, event, row } of [...filed].reverse()) {
		try {
			const { row: { etag } } = await move(row, before.basename, parent(before), event)
			rows.value.unshift({ ...before, etag, asked: fresh(before) ? undefined : before.asked && before.asked.replace(before.etag, etag) })
			total.value++
		} catch {
			missed++
		}
	}
	if (missed) showWarning(n('filing', '%n document could not be moved back. Check it in History.', '%n documents could not be moved back. Check them in History.', missed))
	again = true
	finished()
}

async function analyse(row: Row) {
	if (working.value) return
	working.value = true
	message.value = t('filing', 'Waiting for your AI provider …')
	try {
		const check = async () => {
			if (!sameRevision(row, (await getClient().stat(getRootPath() + '/' + row.current, metadata)).data)) throw Error('Stale')
		}
		await check()
		const suggestion = await classify(row, run, props.hasOcr, async (input: string) => (await api('classification/prompt', { id: Number(row.id), text: input, name: !props.hasOcr })).prompt)
		await check()
		Object.assign(row, suggestion, { conflict: false, ai: true, touched: false })
		message.value = t('filing', 'Check the new name and the folder before you file the document.')
	} catch {
		message.value = t('filing', 'No suggestion. The AI provider is unavailable or the file changed.')
	} finally {
		finished()
	}
}

// The folders are checked regularly, only a change loads the list again.
observe(() => props.watches.map(({ id, path, etag, ai }) => [id, path, etag, ai]).map(watch => JSON.stringify(watch)).join(), load)
observe(() => props.path, () => {
	show()
	rows.value = []
	total.value = 0
	limit.value = 50
	loaded.value = false
	load()
})
// Rules, archive folders or History may have changed something meanwhile.
observe(() => props.visible, visible => {
	if (!visible) {
		// History offers the same undo.
		toast?.hideToast()
		return
	}
	for (const row of rows.value) {
		if (row.place && !row.place.path) row.asked = undefined
	}
	load()
})
// A folder that is not watched has no such check, and a failed request is repeated.
const timer = setInterval(() => {
	if (!document.hidden && props.visible && !working.value && (failed.value || (props.path && !props.watches.some(watch => watch.path === props.path)))) load()
}, 15000)
onMounted(load)
onBeforeUnmount(() => {
	clearInterval(timer)
	clearTimeout(rest)
})
</script>

<style scoped>
.bar { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; min-height: var(--default-clickable-area); margin-bottom: 12px; }
.bar h2 { margin: 0 auto 0 0; }
.position { margin-inline-end: auto; }
small { display: block; font-size: 13px; color: var(--color-text-maxcontrast); }
strong { display: block; font-weight: normal; color: var(--color-text-error); }
.row { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 8px; padding-block: 6px; border-top: 1px solid var(--color-border); }
.open { width: 100%; height: auto; margin: 0; padding: 6px 8px; text-align: start; font-weight: normal; white-space: normal; background: none; border: 0; border-radius: var(--border-radius-element); overflow-wrap: anywhere; }
.open:hover { background: var(--color-background-hover); }
.open b { display: block; }
.more { margin-top: 12px; }
.review { display: grid; grid-template-columns: minmax(0, 1.65fr) minmax(280px, 1fr); align-items: start; gap: 24px; }
.panel { display: grid; gap: 20px; position: sticky; top: 12px; }
.choices { display: grid; gap: 8px; margin-block: 8px; }
.choice { display: flex; align-items: flex-start; gap: 12px; padding: 8px 12px; border: 2px solid var(--color-border-maxcontrast); border-radius: var(--border-radius-element); overflow-wrap: anywhere; cursor: pointer; }
.choice:has(:checked) { border-color: var(--color-primary-element); background: var(--color-primary-element-light); color: var(--color-primary-element-light-text); }
.choice:focus-within { outline: 2px solid var(--color-main-text); }
.choice * { cursor: pointer; }
.choice input { flex: none; min-height: 0; width: 18px; height: 18px; margin: 3px 0 0; accent-color: var(--color-primary-element); }
.choice > span { min-width: 0; }
.new { padding: 1px 8px; border-radius: var(--border-radius-pill); background: var(--color-primary-element); color: var(--color-primary-element-text); font-size: var(--font-size-small, 13px); }
.actions { display: flex; gap: 8px; }
.panel p { margin: 0; }
.panel p[role=alert] { color: var(--color-text-error); }
@media (max-width: 740px) {
	.review { grid-template-columns: minmax(0, 1fr); gap: 16px; }
	.panel { position: static; order: -1; }
}
</style>
