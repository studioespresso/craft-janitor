<script setup>
import { t } from '@craftcms/cp';

defineProps({
    items: { type: Array, default: () => [] },
    more: { type: Boolean, default: false },
});
</script>

<template>
    <ul class="janitor-usage-list">
        <li v-for="(item, i) in items" :key="i">
            <a v-if="item.url" :href="item.url">{{ item.label }}</a>
            <span v-else>{{ item.label }}</span>
            <span v-if="item.type" class="text-quiet"> · {{ item.type }}</span>
        </li>
        <li v-if="more" class="text-quiet">{{ t('and more', {}, 'janitor') }}</li>
    </ul>
</template>

<style scoped>
.janitor-usage-list {
    margin: 0;
    padding: 0;
    list-style: none;
    line-height: 1.4;
    white-space: normal;
}
.janitor-usage-list li + li {
    margin-top: 3px;
}
</style>
