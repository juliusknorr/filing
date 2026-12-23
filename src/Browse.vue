<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="bar">
		<h2>{{ t('filing', 'Browse') }}</h2>
		<NcButton :disabled="loading" @click="choose">{{ t('filing', 'Choose folder') }}</NcButton>
	</div>
	<div class="bar">
		<NcButton :disabled="loading || path === '/'" @click="open(path.slice(0, path.lastIndexOf('/')) || '/')">
			<template #icon><Icon :path="mdiArrowUp" /></template>
			{{ t('filing', 'Up') }}
		</NcButton>
		<b>{{ path }}</b>
	</div>
	<NcTextField v-model="query" type="search" :label="t('filing', 'Search this folder')" />
	<p role="status" v-if="loading">{{ t('filing', 'Reading folder…') }}</p>
	<p v-else-if="failed">{{ t('filing', 'Could not open this folder. Choose another folder or check your access.') }}</p>
	<p v-else-if="!items.length">{{ t('filing', 'No matching folders, PDFs or images.') }}</p>
	<template v-else>
		<h3 v-if="directories.length">{{ t('filing', 'Folders') }}</h3>
		<div class="tiles">
			<button v-for="item in directories" :key="item.basename" @click="open(child(item.basename))">
				<Icon :path="mdiFolder" /><b>{{ item.basename }}</b>
			</button>
		</div>
		<h3 v-if="files.length">{{ t('filing', 'Documents') }}</h3>
		<a v-for="item in files" :key="item.basename" class="document" :href="generateUrl('/f/{id}', { id: item.props.fileid })" target="_blank" rel="noopener">
			<Icon :path="mdiFileDocumentOutline" />{{ item.basename }}<Icon :path="mdiOpenInNew" />
		</a>
		<NcButton v-if="items.length > limit" @click="limit += 60">{{ t('filing', 'Show more') }}</NcButton>
	</template>
</template>
<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import { FilePickerClosed } from '@nextcloud/dialogs'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcButton from '@nextcloud/vue/components/NcButton'
import { mdiFolder, mdiArrowUp, mdiFileDocumentOutline, mdiOpenInNew } from '@mdi/js'
import { metadata } from './filing.js'
import { folderPath } from './scan.js'
import Icon from './Icon.vue'

const props = defineProps<{ initial: string, pick: () => Promise<string> }>()
const emit = defineEmits<{ opened: [path: string] }>()
const path = ref(props.initial || '/')
const query = ref('')
const loading = ref(false)
const failed = ref(false)
const limit = ref(60)
type Entry = { basename: string, type: string, props: { fileid: string } }
const entries = ref<Entry[]>([])
const items = computed(() => entries.value.filter(item => item.basename.toLowerCase().includes(query.value.toLowerCase())))
const visible = computed(() => items.value.slice(0, limit.value))
const directories = computed(() => visible.value.filter(item => item.type === 'directory'))
const files = computed(() => visible.value.filter(item => item.type === 'file'))
const child = (name: string) => (path.value === '/' ? '' : path.value) + '/' + name

async function choose() {
	try {
		await open(await props.pick())
	} catch (error) {
		if (!(error instanceof FilePickerClosed)) failed.value = true
	}
}

async function open(input: string) {
	loading.value = true
	failed.value = false
	query.value = ''
	limit.value = 60
	try {
		path.value = folderPath(input)
		const result = await getClient().getDirectoryContents(getRootPath() + path.value, metadata)
		entries.value = result.data.filter((item: Entry) => !item.basename.startsWith('.')
			&& (item.type === 'directory' || /\.(pdf|png|jpe?g)$/i.test(item.basename)))
			.sort((a: Entry, b: Entry) => a.type.localeCompare(b.type) || a.basename.localeCompare(b.basename))
		emit('opened', path.value)
	} catch {
		failed.value = true
	} finally {
		loading.value = false
	}
}
onMounted(() => open(path.value))
</script>
<style scoped>
.bar { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-bottom: 16px; }
.bar h2 { margin: 0 auto 0 0; }
h3 { font-size: 17px; margin: 24px 0 12px; }
.tiles button { color: var(--color-main-text); }
.tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(185px, 1fr)); gap: 12px; }
.tiles button, .document { display: flex; align-items: center; gap: 12px; padding: 14px; text-align: start; border-radius: var(--border-radius-large); }
.tiles button { background: var(--color-background-dark); min-height: 74px; }
.tiles svg { width: 38px; height: 38px; color: var(--color-primary-element); }
svg { flex-shrink: 0; }
.document svg:last-child { margin-inline-start: auto; color: var(--color-text-maxcontrast); }
.document:hover, .tiles button:hover { background: var(--color-background-hover); }
</style>
