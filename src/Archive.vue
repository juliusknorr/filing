<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('filing', 'Archive folders') }}</h3>
		<p>{{ t('filing', 'Filing makes these documents searchable and learns from them where new ones belong. The extracted text and small previews are stored in the Nextcloud database. Original files stay in place.') }}</p>
		<div v-for="(path, id) in library.roots" :key="id" class="folder">
			<div><b>{{ path || t('filing', 'Folder unavailable') }}</b></div>
			<NcButton variant="tertiary" :disabled="busy || running" :aria-label="t('filing', 'Remove folder')" :title="t('filing', 'Remove folder')" @click="remove(Number(id), path)">
				<template #icon><Icon :path="mdiDeleteOutline" /></template>
			</NcButton>
		</div>
		<template v-if="count">
			<p role="status">{{ status }}</p>
			<NcCheckboxRadioSwitch :disabled="busy || running" :model-value="library.recursive" @update:model-value="load($event ? 'recursive' : 'direct')">{{ t('filing', 'Include subfolders') }}</NcCheckboxRadioSwitch>
		</template>
		<div class="buttons">
			<NcButton :disabled="busy || running" @click="add"><template #icon><Icon :path="mdiPlus" /></template>{{ t('filing', 'Add archive folder') }}</NcButton>
			<template v-if="count">
				<NcButton v-if="running || (library.pending && !library.paused)" variant="tertiary" @click="run">{{ running ? t('filing', 'Stop') : t('filing', 'Index now') }}</NcButton>
				<NcButton variant="tertiary" :disabled="busy || running" @click="load(library.paused ? 'resume' : 'pause')">{{ library.paused ? t('filing', 'Resume indexing') : t('filing', 'Pause indexing') }}</NcButton>
				<NcButton variant="tertiary" :disabled="busy || running" @click="load('rescan')">{{ t('filing', 'Rescan and retry') }}</NcButton>
			</template>
		</div>
		<p v-if="error" role="alert">{{ error }}</p>
	</section>
</template>
<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { n, t } from '@nextcloud/l10n'
import { FilePickerClosed } from '@nextcloud/dialogs'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { mdiDeleteOutline, mdiPlus } from '@mdi/js'
import Icon from './Icon.vue'
import { api } from './api'
import { confirm } from './confirm'
import { folderPath } from './destinations.js'
import { metadata } from './filing.js'

const props = defineProps<{ pick: () => Promise<string> }>()
const library = ref({ roots: {} as Record<string, string | null>, paused: false, recursive: true, pending: 0, failed: 0, total: 0 })
const count = computed(() => Object.keys(library.value.roots).length)
const busy = ref(false)
const running = ref(false)
const error = ref('')
const status = computed(() => {
	const { total, failed, pending, paused } = library.value
	return [
		n('filing', '%n document searchable', '%n documents searchable', Math.max(0, total - failed)),
		failed && t('filing', '{count} without text', { count: failed }),
		paused ? t('filing', 'Indexing paused') : pending && t('filing', '{count} items queued', { count: pending }),
	].filter(Boolean).join(' · ')
})

async function load(action = 'list', id = 0) {
	busy.value = true
	error.value = ''
	try {
		// An indexing step does not count the documents.
		library.value = { ...library.value, ...await api('library', { action, id }) }
	} catch {
		error.value = t('filing', 'Could not update the archive folders. Check your access and try again.')
		running.value = false
	} finally {
		busy.value = false
	}
}
async function add() {
	try {
		const path = folderPath(await props.pick())
		await load('add', Number((await getClient().stat(getRootPath() + path, metadata)).data.props.fileid))
	} catch (e) {
		if (!(e instanceof FilePickerClosed)) error.value = t('filing', 'Choose a private folder you own.')
	}
}
async function remove(id: number, path: string | null) {
	if (await confirm(
		t('filing', 'Remove {folder} from Documents?', { folder: path ?? t('filing', 'Folder unavailable') }, undefined, { escape: false, sanitize: false }),
		t('filing', 'Its extracted text and your edits are deleted. The files stay where they are.'),
		t('filing', 'Remove')
	)) load('remove', id)
}
async function run() {
	if (running.value) {
		running.value = false
		return
	}
	running.value = true
	while (running.value && library.value.pending && !library.value.paused) await load('step')
	running.value = false
	if (!error.value) load()
}
onMounted(() => load())
onBeforeUnmount(() => { running.value = false })
</script>
<style scoped>
.folder { display: flex; align-items: center; gap: 8px; padding-block: 8px; border-top: 1px solid var(--color-border); overflow-wrap: anywhere; }
.folder > div { flex: 1; min-width: 0; }
.buttons { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
</style>
