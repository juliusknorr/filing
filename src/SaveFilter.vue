<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcButton variant="tertiary" :title="t('filing', 'Save filter')" :aria-label="t('filing', 'Save filter')" @click="name = error = ''; open = true">
		<template #icon><Icon :path="mdiFilterPlusOutline" /></template>
	</NcButton>
	<NcDialog v-model:open="open" :name="t('filing', 'Save filter')" is-form @submit="save">
		<NcTextField v-model="name" autofocus maxlength="64" :label="t('filing', 'Name')" :error="Boolean(error)" :helper-text="error" @update:model-value="error = ''" />
		<template #actions>
			<NcButton variant="primary" type="submit" :disabled="busy || !name.trim()">{{ t('filing', 'Save') }}</NcButton>
		</template>
	</NcDialog>
</template>
<script setup lang="ts">
import { ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { mdiFilterPlusOutline } from '@mdi/js'
import Icon from './Icon.vue'
import { api } from './api'
import { nameTaken, saved } from './savedFilters.js'

const props = defineProps<{ view: { search: string, filters: Record<string, string>, oldest: boolean } }>()
const open = ref(false)
const name = ref('')
const error = ref('')
const busy = ref(false)
async function save() {
	if (busy.value || !name.value.trim()) return
	if (nameTaken(saved.value, name.value)) {
		error.value = t('filing', 'A filter with this name already exists.')
		return
	}
	busy.value = true
	try {
		saved.value = await api('filters', { action: 'add', name: name.value, ...props.view })
		open.value = false
	} catch {
		error.value = t('filing', 'Could not save the filter. Try again. You can keep up to 30 filters with different names.')
	} finally {
		busy.value = false
	}
}
</script>
