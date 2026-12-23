<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="paper">
		<div class="controls">
			<NcButton v-if="pages > 1" :disabled="loading || number === 1" @click="render(number - 1)">
				{{ t('filing', 'Previous page') }}
			</NcButton>
			<span v-if="pages">{{ t('filing', 'Page {page} of {total}', { page: number, total: pages }) }}</span>
			<NcButton v-if="pages > 1" :disabled="loading || number === pages" @click="render(number + 1)">
				{{ t('filing', 'Next page') }}
			</NcButton>
			<a :href="link" target="_blank" rel="noopener">{{ t('filing', 'Open original') }} ↗</a>
		</div>
		<p v-if="error" role="alert">{{ t('filing', 'Preview unavailable. Open the original to review it in Nextcloud.') }}</p>
		<p v-else-if="loading" role="status">{{ t('filing', 'Loading preview…') }}</p>
		<div v-show="!loading && !error" class="viewport">
			<canvas v-if="pdf" ref="canvas" :aria-label="name" role="img" />
			<img v-else :src="url" :alt="name" @load="loading = false" @error="error = true">
		</div>
	</div>
</template>

<script setup lang="ts">
import { onMounted, onBeforeUnmount, ref } from 'vue'
import { generateRemoteUrl, generateUrl } from '@nextcloud/router'
import { getRootPath } from '@nextcloud/files/dav'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import type { PDFDocumentLoadingTask, PDFDocumentProxy } from 'pdfjs-dist'

const props = defineProps<{ path: string, name: string, id: string, etag: string }>()
const pdf = /\.pdf$/i.test(props.name)
const url = generateRemoteUrl('dav') + (getRootPath() + props.path).split('/').map(encodeURIComponent).join('/')
const link = generateUrl('/f/{id}', { id: props.id })
const loading = ref(true)
const error = ref(false)
const canvas = ref<HTMLCanvasElement>()
const pages = ref(0)
const number = ref(1)
let task: PDFDocumentLoadingTask | undefined
let document: PDFDocumentProxy
let disposed = false

async function render(index: number) {
	loading.value = true
	try {
		const page = await document.getPage(index)
		if (disposed || !canvas.value) return
		const base = page.getViewport({ scale: 1 })
		const viewport = page.getViewport({ scale: Math.min(1600 / base.width, 2200 / base.height) })
		canvas.value.width = viewport.width
		canvas.value.height = viewport.height
		await page.render({ canvas: canvas.value, viewport }).promise
		number.value = index
		page.cleanup()
	} catch {
		error.value = true
	} finally {
		loading.value = false
	}
}

onMounted(async () => {
	if (!pdf) return
	try {
		const [lib, worker] = await Promise.all([import('pdfjs-dist'), import('pdfjs-dist/build/pdf.worker.min.mjs?url')])
		if (disposed) return
		lib.GlobalWorkerOptions.workerSrc = worker.default
		task = lib.getDocument({ url, httpHeaders: { 'If-Match': '"' + props.etag + '"' }, enableXfa: false })
		document = await task.promise
		pages.value = document.numPages
		await render(1)
	} catch {
		error.value = true
	}
})

onBeforeUnmount(() => {
	disposed = true
	task?.destroy()
})
</script>

<style scoped>
.paper { min-width: 0; background: var(--color-background-dark); padding: 14px; border-radius: var(--border-radius-large); }
.controls { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 12px; }
a { margin-inline-start: auto; text-decoration: underline; }
.viewport { max-height: 65vh; overflow: auto; }
canvas, img { display: block; width: 100%; height: auto; margin: auto; }
@media (max-width: 740px) { .viewport { max-height: 40vh; } }
</style>
