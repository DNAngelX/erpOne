<script setup lang="ts">
defineProps<{ label: string; tone?: 'success' | 'warning' | 'neutral' | 'danger' | 'info' }>()
</script>

<template>
    <span class="status-badge" :data-tone="tone ?? 'neutral'"><span aria-hidden="true" />{{ label }}</span>
</template>
