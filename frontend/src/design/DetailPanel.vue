<script setup lang="ts">
defineProps<{ title: string; subtitle?: string; fields: { label: string; value: string | number }[] }>()
</script>

<template>
    <article class="surface detail-panel">
        <header class="card-heading">
            <div>
                <h2>{{ title }}</h2>
                <p v-if="subtitle">{{ subtitle }}</p>
            </div>
            <slot name="status" />
        </header>
        <dl class="detail-list">
            <div v-for="field in fields" :key="field.label">
                <dt>{{ field.label }}</dt>
                <dd>{{ field.value }}</dd>
            </div>
        </dl>
        <slot />
    </article>
</template>
