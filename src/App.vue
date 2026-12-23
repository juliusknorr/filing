<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="Filing">
		<NcAppNavigation>
			<template #list>
				<NcAppNavigationItem v-for="tab in tabs" :key="tab.id" :name="tab.title"
					:active="mode === tab.id || (mode === 'browse' && tab.id === 'documents')" :inert="busy || working || (tab.id === 'review' && !rows.length)"
					@click.prevent="navigate(tab.id)">
					<template #icon><Icon :path="tab.icon" /></template>
					<template v-if="tab.id === 'inbox' && folder" #counter>
						<NcCounterBubble :count="pending.length" :active="mode === tab.id" />
					</template>
				</NcAppNavigationItem>
			</template>
		</NcAppNavigation>
		<NcAppContent>
		<section class="filing">
		<Documents v-if="mode === 'documents'" :pick="pickFolder" @browse="mode = 'browse'" />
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
					<NcTextField v-model="selected.suggested" :disabled="working" :label="t('filing', 'New name')" @update:model-value="selected.conflict = false" />
					<strong v-if="!moving && selected.conflict">{{ t('filing', 'Name conflict') }}</strong>
					<strong v-else-if="!validName(selected.basename, selected.suggested)">{{ t('filing', 'Use a valid name and keep the original extension.') }}</strong>
					<h3>{{ t('filing', 'Current folder') }}</h3>
					<p>{{ fullPath.slice(0, -selected.basename.length) }}</p>
					<h3>{{ t('filing', 'Destination') }}</h3>
					<p>{{ destination }}</p>
					<template v-if="recommendation && !selected.destination">
						<p>{{ t('filing', 'Matching words in this folder or its documents: {words}', { words: recommendation.words }) }}</p>
					</template>
					<div class="bar">
						<NcButton :disabled="working" @click="chooseDestination">{{ t('filing', 'Change folder') }}</NcButton>
						<NcButton variant="tertiary" v-if="moving" :disabled="working" @click="selected.destination = parent(selected)">{{ t('filing', 'Keep here') }}</NcButton>
					</div>
					<NcButton variant="tertiary" v-if="currentWatch && parent(selected) === folder" :disabled="working" @click="fromExample(selected)">
						{{ t('filing', 'Create rule from this document') }}
					</NcButton>
					<p v-if="selected.category">{{ selected.category }}</p>
					<p v-if="hasText">{{ hasOcr ? t('filing', 'Classify sends this document to your configured OCR and AI providers.') : t('filing', 'Classify sends only the file name to your configured AI provider.') }}</p>
					<div class="bar">
						<NcButton v-if="hasText" :disabled="working" @click="analyse(selected)">{{ t('filing', 'Classify') }}</NcButton>
						<NcButton variant="primary" :disabled="working || (!moving && (selected.conflict || selected.basename === selected.suggested)) || !validName(selected.basename, selected.suggested)" @click="change(selected, selected.suggested, false, destination)">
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
		<template v-else-if="mode === 'rules'">
			<div class="bar">
				<h2>{{ editing ? (replacing ? t('filing', 'Edit rule') : t('filing', 'New rule')) : t('filing', 'Rules') }}</h2>
			</div>
			<div v-if="editing" class="rule">
				<h3>{{ t('filing', 'Automatic filing for {folder}', { folder: editing.path }) }}</h3>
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
				<template v-else-if="editing.path === folder">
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
					<NcButton variant="primary" :disabled="working || !targetPath || tags.length > 10 || (!!example && !!group.id && !subpath) || !validDraft || (contentRule && !!pattern && (!validPattern || (!!example && !proposed)))" @click="setRule(editing.id)">{{ replacing ? t('filing', 'Save changes') : t('filing', 'Enable automatic filing') }}</NcButton>
					<NcButton variant="tertiary" :disabled="working" @click="closeEditor">{{ t('filing', 'Cancel') }}</NcButton>
				</div>
			</div>
			<template v-else>
				<p v-if="!watches.length">{{ t('filing', 'Watch a folder in Inbox to start creating rules.') }}</p>
				<section v-for="watch in watches" :key="watch.id" class="rule-list">
					<div class="bar">
						<h3>{{ watch.path || t('filing', 'Folder unavailable') }}</h3>
						<NcButton v-if="watch.path && watch.rules.length" :disabled="working" @click="simulation = watch">{{ t('filing', 'Test rules') }}</NcButton>
						<NcButton v-if="watch.path" :disabled="working || watch.rules.length >= 10" @click="configure(watch)">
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
						<NcButton variant="tertiary" :disabled="working || !watch.path" :aria-label="t('filing', 'Edit rule')" :title="t('filing', 'Edit rule')" @click="configure(watch, rule)">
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
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { emit } from '@nextcloud/event-bus'
import { candidates, draftRule, matches } from './rules.js'
import { api } from './api'
import { historyRow, latestByFile, isFiled, mergeRows } from './activity.js'
import { parent, suggest } from './destinations.js'
import Icon from './Icon.vue'
import Simulation from './Simulation.vue'
import MailImport from './MailImport.vue'
const mailWatch = ref(null)
import Documents from './Documents.vue'
import Browse from './Browse.vue'
import { mdiDeleteOutline, mdiTune, mdiPencilOutline, mdiPlus, mdiArrowLeft, mdiChevronLeft, mdiChevronRight, mdiHistory, mdiUndo, mdiInboxOutline, mdiFolderOpenOutline, mdiFileDocumentOutline, mdiClipboardCheckOutline } from '@mdi/js'
import DocumentPreview from './DocumentPreview.vue'
import { onBeforeUnmount, computed, ref, shallowRef, onMounted } from 'vue'
import { t } from '@nextcloud/l10n'
import NcSelectTags from '@nextcloud/vue/components/NcSelectTags'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcButton from '@nextcloud/vue/components/NcButton'
import { FilePickerClosed, getFilePickerBuilder } from '@nextcloud/dialogs'
import '@nextcloud/dialogs/style.css'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { scan, folderPath } from './scan.js'

import NcTextField from '@nextcloud/vue/components/NcTextField'
import { classify, metadata, ocr, rename, sameRevision, text, validName } from './filing.js'
import { request, run } from './tasks'

type Row = { filed?: boolean, destination?: string, current: string, basename: string, suggested: string, conflict: boolean, category?: string, id: string, etag: string }
type Entry = { phase: string, automatic: number, id: number, file_id: number, source_path: string, target_path: string, revision: string, reverses: number, created_at: number }
type Watch = { mailSkipped: { name: string, reason: 'size' | 'type' }[], mailFailure: 'failed' | 'retrying' | null, mailUnavailable: boolean, rules: Array<{ grouping?: string, tags?: number[], labels?: string[], pattern?: string, content?: boolean, prefix: string, words: string[], destination: string, generation: string }>, id: number, path: string, etag: string, changed: boolean }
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
const editing = ref<Watch>()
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
const previewMatches = computed(() => rows.value.filter(row => parent(row) === editing.value?.path
	&& (extracted.value ? row.id === sample.value?.id && validDraft.value : wordRule.value ? matches(row.basename, tokens.value) : prefix.value && row.basename.startsWith(prefix.value))))
const overlap = computed(() => previewMatches.value.some(row => editing.value?.rules.some(rule => rule.generation !== replacing.value && (
	rule.content ? matches(extracted.value, rule.words, true) : rule.prefix ? row.basename.startsWith(rule.prefix) : matches(row.basename, rule.words)))))

function fromExample(row: Row) {
	if (!currentWatch.value) return
	configure(currentWatch.value)
	sample.value = row
	example.value = row.basename
	terms.value = candidates(row.basename).slice(0, 2).join(' ')
	targetPath.value = moving.value ? destination.value : ''
}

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

function configure(watch: Watch, rule?: Watch['rules'][number]) {
	removing.value = ''
	mode.value = 'rules'
	replacing.value = rule?.generation ?? ''
	condition.value = conditions[rule?.content ? 2 : rule?.words?.length ? 1 : 0]
	tags.value = rule?.labels === null ? [] : [...(rule?.tags ?? [])]
	group.value = groups.find(item => item.id === rule?.grouping) ?? groups[0]
	pattern.value = rule?.pattern ?? ''
	sample.value = undefined
	fields.value = {}
	extracted.value = example.value = ''
	editing.value = watch
	terms.value = rule?.words?.join(' ') ?? ''
	prefix.value = rule?.prefix ?? ''
	targetPath.value = rule?.destination ?? ''
	serviceError.value = rule?.labels === null ? t('filing', 'Some tags are unavailable. Select tags again before saving.') : ''
}

async function pickTarget() {
	try {
		targetPath.value = folderPath(await pickFolder())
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
		if (!watch || watch.etag === scannedRevision || mode.value !== 'inbox' || busy.value || working.value || iterator.value) return
		const old = rows.value
		const undo = last.value
		await start(watch.path, recursive.value)
		rows.value = mergeRows(old, rows.value)
		last.value = undo
	} catch {
		serviceError.value = t('filing', 'Could not refresh watched folders.')
	} finally {
		refreshing = false
	}
}
onBeforeUnmount(() => clearInterval(timer))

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
		Object.assign(row, suggestion, { conflict: false })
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
const mode = ref('inbox')
const browsePath = ref('')
const isMobile = useIsMobile()
function navigate(tab: string) {
	if (busy.value || working.value || (tab === 'review' && !rows.value.length)) return
	simulation.value = undefined
	if (mode.value === 'rules') closeEditor()
	if (isMobile.value) emit('toggle-navigation', { open: false })
	if (tab === 'review') {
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
const recommendation = computed(() => suggest(selected.value, folders, rows.value))
const destination = computed(() => selected.value.destination ?? recommendation.value?.path ?? parent(selected.value))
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
	} catch {
		failed.value = true
		iterator.value = undefined
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	request('tasktypes').then(({ types }) => {
		hasText.value = Boolean(types[text])
		hasOcr.value = Boolean(types[ocr])
	}).catch(() => { hasText.value = false })
	await Promise.all([loadHistory(), refreshWatches()])
	timer = setInterval(refreshWatches, 15000)
	if (!location.hash) {
		const first = watches.value.find(item => item.path)
		if (first && !folder.value) await openWatch(first.path)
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
strong.matched { color: var(--color-text-success, var(--color-main-text)); }
.review { display: grid; grid-template-columns: minmax(0, 1.65fr) minmax(300px, 1fr); gap: 24px; }
.bar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
.filing-pager { gap: 4px; }
.filing-pager > span { margin-inline-start: auto; }
.routing { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr)); gap: 12px; margin-block: 12px; }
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
