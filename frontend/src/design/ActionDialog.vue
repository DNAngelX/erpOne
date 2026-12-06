<script setup lang="ts">
import Dialog from 'primevue/dialog'
defineProps<{ title: string }>()
const open = defineModel<boolean>({ required: true })
</script>

<template>
    <Dialog
        v-model:visible="open"
        :header="title"
        modal
        append-to="body"
        class="erp-dialog"
        :draggable="false"
    >
        <slot />
    </Dialog>
</template>
