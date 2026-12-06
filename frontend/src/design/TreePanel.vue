<script setup lang="ts">
import Tree from 'primevue/tree'
import type { TreeNode } from 'primevue/treenode'
defineProps<{ nodes: TreeNode[]; label: string }>()
const selected = defineModel<Record<string, boolean>>({ required: true })
</script>
<template>
    <Tree v-model:selection-keys="selected" :value="nodes" selection-mode="single" :aria-label="label" />
</template>
