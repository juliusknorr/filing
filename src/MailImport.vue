<!-- SPDX-FileCopyrightText: 2026 Julius Knorr -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcDialog :name="t('filing', 'Import from Mail into {folder}', { folder: watch.path })" :no-close="busy" @update:open="!$event && $emit('close')">
		<div class="mail-import">
			<NcRadioGroup v-model="mode" :label="t('filing', 'Import mode')" hide-label @update:model-value="status = ''">
				<NcRadioGroupButton value="auto" :disabled="busy" :label="t('filing', 'Automatic')" />
				<NcRadioGroupButton value="single" :disabled="busy" :label="t('filing', 'One message')" />
			</NcRadioGroup>
			<template v-if="mode === 'auto'">
				<p>{{ t('filing', 'Save PDF, JPEG and PNG attachments from new messages. Filing skips inline images and repeat imports. Existing filing rules apply.') }}</p>
				<NcSelect v-model="box" :options="boxes" :disabled="busy || !!active" :input-label="t('filing', 'Mailbox')" />
			</template>
			<template v-else>
				<NcTextField v-model="link" :disabled="busy" :label="t('filing', 'Mail message link')" @update:model-value="items = []; status = ''" />
				<NcCheckboxRadioSwitch v-for="item in items" :key="item.hash" v-model="item.checked" :disabled="busy">{{ item.name }}</NcCheckboxRadioSwitch>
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
import { ref, onMounted } from 'vue'
import { t } from '@nextcloud/l10n'
import { getRootUrl } from '@nextcloud/router'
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
const mode = ref('auto')
const boxes = ref([])
const box = ref(null)
const active = ref(0)
const busy = ref(false)
const status = ref('')
const items = ref([])
const link = ref('')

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
			boxes.value = result.boxes
			active.value = result.active
			box.value = boxes.value.find(b => b.id === active.value) ?? null
		} else if (action === 'preview') {
			items.value = result.map(i => ({ ...i, checked: true }))
			if (!items.value.length) status.value = t('filing', 'No supported attachments found.')
		} else if (action === 'import') {
			items.value = []
			status.value = t('filing', 'New files imported: {count}', { count: result.count })
		} else {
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
</style>
