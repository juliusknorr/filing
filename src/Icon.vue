<!--
 SPDX-FileCopyrightText: 2026 Julius Knorr
 SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<svg aria-hidden="true" width="21" height="21" viewBox="0 0 24 24" fill="currentColor"><path :d="path" /></svg>
</template>
<script setup lang="ts">
defineProps<{ path: string }>()
</script>
