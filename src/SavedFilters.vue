<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppNavigationItem v-for="filter in saved" :key="filter.id" :name="filter.name" :href="filterLink(filter.id)"
		:active="active === filter.id" editable :edit-label="t('filing', 'Rename')"
		@click.exact.prevent="emit('open', { filter: filter.id })" @update:name="rename(filter, $event)">
		<template #icon><Icon :path="mdiFilterOutline" /></template>
		<template #actions>
			<NcActionButton close-after-click @click="change({ action: 'delete', id: filter.id })">
				<template #icon><Icon :path="mdiDeleteOutline" /></template>
				{{ t('filing', 'Delete') }}
			</NcActionButton>
		</template>
	</NcAppNavigationItem>
</template>
<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import { mdiDeleteOutline, mdiFilterOutline } from '@mdi/js'
import Icon from './Icon.vue'
import { api } from './api'
import { filterLink, nameTaken, saved } from './savedFilters.js'

defineProps<{ active?: string }>()
const emit = defineEmits(['open'])
async function rename(filter: { id: string, name: string }, name: string) {
	if (!name.trim() || name === filter.name) return
	if (nameTaken(saved.value, name, filter.id)) showError(t('filing', 'A filter with this name already exists.'))
	else await change({ action: 'rename', id: filter.id, name })
}
async function change(body: object) {
	try {
		saved.value = await api('filters', body)
	} catch {
		showError(t('filing', 'Could not change the filter. Reload the page and try again.'))
	}
}
</script>
