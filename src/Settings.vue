<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="settings">
		<h2>{{ t('filing', 'Settings') }}</h2>
		<section>
			<h3>{{ t('filing', 'Watched folders') }}</h3>
			<p>{{ t('filing', 'New PDFs and images directly in these folders appear in the Inbox.') }}</p>
			<div v-for="watch in watches" :key="watch.id" class="watch">
				<div class="folder">
					<div>
						<b>{{ watch.path || t('filing', 'Folder unavailable') }}</b>
						<small role="status">{{ summary(watch) }}</small>
						<strong v-if="watch.mailFailure === 'failed'" role="alert">{{ t('filing', 'Mail import failed. Open Import from Mail to retry.') }}</strong>
						<small v-else-if="watch.mailFailure" role="status">{{ t('filing', 'Mail import failed. Nextcloud will retry automatically.') }}</small>
						<strong v-else-if="watch.mailUnavailable" role="alert">{{ t('filing', 'Mail integration unavailable. Check that Mail is enabled and compatible.') }}</strong>
						<small v-if="watch.mailSkipped.length" role="status">{{ t('filing', 'Some Mail attachments were skipped. Open Import from Mail for details.') }}</small>
					</div>
					<NcButton :aria-expanded="String(open === watch.id)" :aria-label="t('filing', 'Edit {folder}', { folder: watch.path ?? '' }, undefined, plain)" @click="open = open === watch.id ? 0 : watch.id">{{ t('filing', 'Edit') }}</NcButton>
				</div>
				<div v-if="open === watch.id" class="edit">
					<template v-if="watch.path">
						<NcCheckboxRadioSwitch type="switch" :model-value="!!watch.ai" :disabled="working || (!watch.ai && !canClassify(watch))" aria-describedby="filing-ai-hint" @update:model-value="toggleAi(watch, $event)">
							{{ t('filing', 'Suggest type, name and folder with AI') }}
						</NcCheckboxRadioSwitch>
						<p id="filing-ai-hint">{{ hint(watch) }}</p>
					</template>
					<div class="buttons">
						<NcButton :disabled="working" @click="emit('rules', watch)">{{ t('filing', 'Rules ({count})', { count: watch.rules.length }) }}</NcButton>
						<NcButton v-if="watch.path || watch.mailFailure || watch.mailUnavailable || watch.mailSkipped.length" :disabled="working" @click="mailWatch = watch">{{ t('filing', 'Import from Mail') }}</NcButton>
						<NcButton variant="tertiary" :disabled="working" @click="stopWatching(watch)">{{ t('filing', 'Stop watching') }}</NcButton>
					</div>
				</div>
			</div>
			<div class="buttons">
				<NcButton :disabled="working" @click="emit('watch')"><template #icon><Icon :path="mdiPlus" /></template>{{ t('filing', 'Add watched folder') }}</NcButton>
			</div>
			<p v-if="error" role="alert">{{ error }}</p>
		</section>
		<MailImport v-if="mailWatch" :key="mailWatch.id" :watch="watches.find(({ id }) => id === mailWatch!.id) ?? mailWatch" @close="mailWatch = undefined; refresh().catch(() => {})" />
		<Archive :pick="pick" />
	</div>
</template>
<script setup lang="ts">
import { ref } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { mdiPlus } from '@mdi/js'
import Archive from './Archive.vue'
import Icon from './Icon.vue'
import MailImport from './MailImport.vue'
import { api } from './api'
import { confirm } from './confirm'
import type { Rule } from './Rules.vue'

export type Watch = { mailSkipped: { name: string, reason: 'size' | 'type' }[], mailFailure: 'failed' | 'retrying' | null, mailUnavailable: boolean, rules: Rule[], id: number, path: string | null, etag: string | null,
	/** Number of files per state, or null if the folder did not opt in. */
	ai: Record<string, number> | null, aiLimit: { daily: number, exhausted: boolean } }

const props = defineProps<{ hasText: boolean, pick: () => Promise<string> }>()
const emit = defineEmits<{ rules: [watch: Watch], watch: [] }>()
const watches = defineModel<Watch[]>('watches', { required: true })
const working = defineModel<boolean>('working', { required: true })
const error = defineModel<string>('error', { required: true })

const plain = { escape: false, sanitize: false }
const open = ref(0)
const mailWatch = ref<Watch>()

function summary({ rules, ai, aiLimit }: Watch) {
	const { queued = 0, running = 0, failed = 0, unreadable = 0 } = ai ?? {}
	return [
		rules.length ? n('filing', '%n rule', '%n rules', rules.length) : t('filing', 'No rules'),
		ai && t('filing', 'AI suggestions on'),
		queued + running && n('filing', '%n file waiting', '%n files waiting', queued + running),
		queued && aiLimit.exhausted && t('filing', 'Daily limit reached, continues tomorrow'),
		failed && n('filing', '%n file failed', '%n files failed', failed),
		unreadable && n('filing', '%n file without readable text', '%n files without readable text', unreadable),
	].filter(Boolean).join(' · ')
}
const canClassify = ({ aiLimit }: Watch) => props.hasText && aiLimit.daily > 0
function hint({ aiLimit }: Watch) {
	if (!aiLimit.daily) return t('filing', 'Your administrator has switched this off.')
	if (!props.hasText) return t('filing', 'Needs an AI provider for text. Ask your administrator to set one up.')
	return t('filing', 'Sends the text of all documents in this folder, and the names of folders that may fit, to the AI provider set up by your administrator. At most {daily} documents a day. Nothing is filed until you do it in the Inbox.', { daily: aiLimit.daily })
}

async function refresh() {
	watches.value = await api('watches')
}
async function act(failure: string, action: () => Promise<unknown>) {
	working.value = true
	error.value = ''
	try {
		await action()
	} catch {
		error.value = failure
	} finally {
		working.value = false
	}
}
const toggleAi = ({ id, path, aiLimit: { daily } }: Watch, enabled: boolean) => act(t('filing', 'Could not change the AI suggestions. Try again.'), async () => {
	// Half of the daily limit is kept for new documents.
	const perDay = Math.max(1, Math.floor(daily / 2))
	const { total } = enabled ? await api('inbox', { path, limit: 1 }) : { total: 0 }
	if (total && !await confirm(
		t('filing', 'Suggest with AI'),
		n('filing', 'Send the text of %n document in this folder to your AI provider?', 'Send the text of %n documents in this folder to your AI provider?', total) + ' ' + t('filing', 'New documents follow automatically.')
			+ (total > perDay ? ' ' + t('filing', 'At {count} a day this takes about {days} days.', { count: perDay, days: Math.ceil(total / perDay) }) : ''),
		t('filing', 'Send')
	)) return
	await api('classification', { id, enabled })
	await refresh()
})
const stopWatching = ({ id, path, rules }: Watch) => act(t('filing', 'Could not update the watched folders. Try again.'), async () => {
	if (!await confirm(
		t('filing', 'Stop watching {folder}?', { folder: path ?? t('filing', 'Folder unavailable') }, undefined, plain),
		rules.length ? n('filing', '%n rule of this folder is deleted. The files stay where they are.', '%n rules of this folder are deleted. The files stay where they are.', rules.length)
			: t('filing', 'The files stay where they are.'),
		t('filing', 'Stop watching')
	)) return
	await api('watch', { id, action: 'remove' })
	await refresh()
})
</script>
<style scoped>
.settings { max-width: 760px; }
.settings :deep(section) { margin-bottom: 32px; }
.settings :deep(p) { color: var(--color-text-maxcontrast); }
.settings :deep(p[role=alert]), strong { color: var(--color-text-error); }
small, strong { display: block; font-size: 13px; font-weight: normal; }
small { color: var(--color-text-maxcontrast); }
.watch { padding-block: 8px; border-top: 1px solid var(--color-border); overflow-wrap: anywhere; }
.folder { display: flex; align-items: center; gap: 8px; }
.folder > div { flex: 1; min-width: 0; }
.edit { padding: 8px 0 12px 16px; }
.buttons { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
</style>
