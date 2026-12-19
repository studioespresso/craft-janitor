<script setup>
import { onMounted, ref } from 'vue';
import { t } from '@craftcms/cp';
import UsageList from './UsageList.vue';

const props = defineProps({
    url: { type: String, required: true },
    active: { type: Boolean, default: false },
});

const usage = ref(null);
const failed = ref(false);

onMounted(async () => {
    try {
        const response = await fetch(props.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!response.ok) {
            throw new Error(response.statusText);
        }
        usage.value = await response.json();
    } catch {
        failed.value = true;
    }
});
</script>

<template>
    <div class="janitor-usage-panel" role="status" aria-live="polite">
        <p v-if="failed" class="error">{{ t('Couldn’t look up where this asset is used.', {}, 'janitor') }}</p>
        <p v-else-if="!usage" class="text-quiet">
            <craft-spinner :label="t('Looking it up…', {}, 'janitor')"></craft-spinner>
        </p>
        <UsageList v-else-if="usage.items.length" :items="usage.items" :more="usage.more" />
        <p v-else-if="usage.used" class="text-quiet">{{ t('Used, according to custom code on this site.', {}, 'janitor') }}</p>
        <p v-else class="text-quiet">{{ t('Not used anywhere.', {}, 'janitor') }}</p>
    </div>
</template>

<style scoped>
.janitor-usage-panel {
    padding: var(--c-spacing-lg, 16px) var(--cp-container-padding, 24px);
}
.janitor-usage-panel p {
    margin: 0;
}
</style>
