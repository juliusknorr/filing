<!-- SPDX-FileCopyrightText: 2026 Julius Knorr -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcDialog :name="t('filing', 'Import from Mail into {folder}', { folder: watch.path || t('filing', 'Unavailable folder') })" :no-close="busy" @update:open="!$event && $emit('close')">
		<div class="mail-import">
			<NcRadioGroup v-model="mode" :label="t('filing', 'Import mode')" hide-label @update:model-value="status = ''">
				<NcRadioGroupButton value="auto" :disabled="busy" :label="t('filing', 'Automatic')" />
				<NcRadioGroupButton value="single" :disabled="busy" :label="t('filing', 'One message')" />
			</NcRadioGroup>
			<template v-if="mode === 'auto'">
				<p>{{ t('filing', 'Save PDF, JPEG and PNG attachments from new messages. Filing skips inline attachments and repeat imports. Existing filing rules apply.') }}</p>
				<NcNoteCard v-if="unavailable || failure" type="warning">
					<p v-if="unavailable">{{ t('filing', 'Check folder permissions and that a compatible version of Mail is enabled.') }}</p>
					<p v-if="failure === 'retrying'">{{ t('filing', 'Mail import failed. Nextcloud will retry automatically.') }}</p>
					<template v-if="failure === 'failed'">
						<p>{{ t('filing', 'Some messages could not be imported after three retries.') }}</p>
						<div class="buttons">
							<NcButton :disabled="busy || unavailable" @click="run('retry')">{{ t('filing', 'Retry failed imports') }}</NcButton>
							<NcButton variant="tertiary" :disabled="busy" @click="run('dismiss-failed')">{{ t('filing', 'Dismiss failed imports') }}</NcButton>
						</div>
					</template>
				</NcNoteCard>
				<NcNoteCard v-if="autoSkipped.length" type="info" :heading="t('filing', 'Skipped attachments')">
					<ul>
						<li v-for="(item, index) in autoSkipped" :key="index">{{ describe(item) }}</li>
					</ul>
					<NcButton variant="tertiary" :disabled="busy" @click="run('dismiss-skipped')">{{ t('filing', 'Dismiss skipped attachments') }}</NcButton>
				</NcNoteCard>
				<NcSelect v-if="!unavailable" v-model="box" :options="boxes" :disabled="busy || !!active" :input-label="t('filing', 'Mailbox')" />
			</template>
			<template v-else>
				<NcTextField v-model="link" :disabled="busy" :label="t('filing', 'Mail message link')" @update:model-value="items = []; skipped = []; status = ''" />
				<NcCheckboxRadioSwitch v-for="item in items" :key="item.hash" v-model="item.checked" :disabled="busy">{{ item.name }}</NcCheckboxRadioSwitch>
				<NcNoteCard v-if="skipped.length" type="info" :heading="t('filing', 'Skipped attachments')">
					<ul>
						<li v-for="(item, index) in skipped" :key="index">{{ describe(item) }}</li>
					</ul>
				</NcNoteCard>
			</template>
			<p v-if="busy || status" role="status">{{ busy ? t('filing', 'Working…') : status }}</p>
		</div>
		<template #actions>
			<NcButton :disabled="busy" @click="$emit('close')">{{ t('filing', 'Close') }}</NcButton>
			<template v-if="mode === 'auto'">
				<NcButton v-if="active" :disabled="busy" @click="run('disable')">{{ t('filing', 'Stop automatic imports') }}</NcButton>
				<NcButton v-else variant="primary" :disabled="busy || !box" @click="run('enable')">{{ t('filing', 'Enable automatic imports') }}</NcButton>
			</template>
			<NcButton v-else-if="items.length" variant="primary" :disabled="busy || !items.some(i => i.checked)" @click="run('import')">{{ t('filing', 'Import selected') }}</NcButton>
			<NcButton v-else variant="primary" :disabled="busy || !link" @click="run('preview')">{{ t('filing', 'Preview attachments') }}</NcButton>
		</template>
	</NcDialog>
</template>

<script setup>
import { ref, onMounted, watch as observe } from 'vue'
import { t } from '@nextcloud/l10n'
import { getRootUrl } from '@nextcloud/router'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { api } from './api'

defineEmits(['close'])
const props = defineProps(['watch'])
const failure = ref(props.watch.mailFailure)
observe(() => props.watch.mailFailure, value => { failure.value = value })
const autoSkipped = ref(props.watch.mailSkipped)
observe(() => props.watch.mailSkipped, value => { autoSkipped.value = value })
const unavailable = ref(false)
const mode = ref('auto')
const boxes = ref([])
const box = ref(null)
const active = ref(0)
const busy = ref(false)
const status = ref('')
const items = ref([])
const skipped = ref([])
const link = ref('')

function describe({ name, reason }) {
	return reason === 'size'
		? t('filing', '{name}: larger than 20 MiB', { name: name || t('filing', 'Unnamed attachment') }, { escape: false, sanitize: false })
		: t('filing', '{name}: not a supported PDF, JPEG or PNG file', { name: name || t('filing', 'Unnamed attachment') }, { escape: false, sanitize: false })
}

function messageId() {
	const url = new URL(link.value)
	const base = getRootUrl() + '/'
	if (url.origin !== location.origin || !url.pathname.startsWith(base)) throw Error()
	const match = /^(?:index\.php\/)?apps\/mail\/box\/(?:[^/]+\/)?[^/]+\/thread\/(\d+)\/?$/.exec(url.pathname.slice(base.length))
	if (!match) throw Error()
	return Number(match[1])
}

async function run(action) {
	busy.value = true
	status.value = ''
	try {
		const message = ['preview', 'import'].includes(action) ? messageId() : 0
		const selected = items.value.filter(i => i.checked).map(i => i.hash)
		const result = await api('mail', { id: props.watch.id, action, box: box.value?.id ?? 0, message, selected })
		if (action === 'settings') {
			unavailable.value = result.unavailable
			boxes.value = result.boxes
			active.value = result.active
			box.value = boxes.value.find(b => b.id === active.value) ?? null
		} else if (action === 'retry') {
			failure.value = 'retrying'
		} else if (action === 'dismiss-failed') {
			failure.value = result.pending ? 'retrying' : null
		} else if (action === 'dismiss-skipped') {
			autoSkipped.value = []
		} else if (action === 'preview') {
			skipped.value = result.skipped
			items.value = result.items.map(i => ({ ...i, checked: true }))
			if (!items.value.length) status.value = t('filing', 'No supported attachments found.')
		} else if (action === 'import') {
			items.value = []
			status.value = t('filing', 'New files imported: {count}', { count: result.count })
		} else {
			failure.value = null
			autoSkipped.value = []
			active.value = action === 'enable' ? box.value.id : 0
			status.value = active.value ? t('filing', 'Automatic imports enabled.') : t('filing', 'Automatic imports stopped.')
		}
	} catch {
		status.value = t('filing', 'Check Mail access, the message link and folder permissions.')
	} finally {
		busy.value = false
	}
}
onMounted(() => run('settings'))
</script>

<style scoped>
.mail-import {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));
	padding: var(--default-grid-baseline);
}
.buttons {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
}
</style>
