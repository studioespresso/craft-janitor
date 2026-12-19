<script setup>
// Utilities → Janitor. The page data comes from JanitorUtility::pageData(); changing the tab, filters, sort or page
// visits the utility again with new query params, so the server does all the querying.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { t } from '@craftcms/cp';
import UsageList from './UsageList.vue';

const props = defineProps({
    page: { type: Object, required: true },
});

const tr = (message, params = {}) => t(message, params, 'janitor');

// Filters are edited locally and applied with the Filter button
const volume = ref(props.page.filters.volume ?? '');
const kind = ref(props.page.filters.kind ?? '');
const olderThan = ref(props.page.filters.olderThan ?? '');
const unusedOnly = ref(!!props.page.filters.unused);

const baseParams = computed(() => {
    const { tab, sort, dir, filters } = props.page;
    return Object.fromEntries(
        Object.entries({
            tab,
            sort,
            dir,
            volume: filters.volume,
            kind: filters.kind,
            olderThan: filters.olderThan,
            unused: filters.unused ? 1 : null,
        }).filter(([, value]) => value !== null && value !== '' && value !== undefined),
    );
});

function visit(params) {
    router.get(props.page.urls.utility, params, { preserveScroll: true });
}

function sortBy(column) {
    const dir = props.page.sort === column && props.page.dir === 'desc' ? 'asc' : 'desc';
    visit({ ...baseParams.value, sort: column, dir });
}

function sortIndicator(column) {
    if (props.page.sort !== column) {
        return '';
    }
    return props.page.dir === 'desc' ? ' ↓' : ' ↑';
}

function ariaSort(column) {
    if (props.page.sort !== column) {
        return undefined;
    }
    return props.page.dir === 'desc' ? 'descending' : 'ascending';
}

function applyFilters() {
    visit({
        tab: props.page.tab,
        sort: props.page.sort,
        dir: props.page.dir,
        ...(volume.value ? { volume: volume.value } : {}),
        ...(kind.value ? { kind: kind.value } : {}),
        ...(Number(olderThan.value) > 0 ? { olderThan: Number(olderThan.value) } : {}),
        ...(props.page.tab === 'largest' && unusedOnly.value ? { unused: 1 } : {}),
    });
}

function goToPage(page) {
    visit({ ...baseParams.value, page });
}

// Scanning
const scanning = ref(false);

function scanNow() {
    scanning.value = true;
    router.post(props.page.urls.scan, {}, { preserveScroll: true, onFinish: () => (scanning.value = false) });
}

const job = ref(props.page.scanJob);
const scanStopped = ref(false);
let pollTimer = null;

async function poll() {
    let data;
    try {
        const response = await fetch(props.page.urls.status, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        data = await response.json();
    } catch {
        pollTimer = setTimeout(poll, 10000);
        return;
    }
    if (data.time !== props.page.summary.time) {
        router.reload({ preserveScroll: true });
        return;
    }
    if (!data.job) {
        scanStopped.value = true;
        return;
    }
    job.value = data.job;
    pollTimer = setTimeout(poll, 2500);
}

onMounted(() => {
    // Our own status action rather than Craft's queue tracker: reload once the scan time changes
    if (props.page.scanJob) {
        pollTimer = setTimeout(poll, 2500);
    }
});
onBeforeUnmount(() => clearTimeout(pollTimer));

const jobLabel = computed(() => {
    if (!job.value) {
        return '';
    }
    return job.value.running ? `${job.value.label || tr('Scanning')} (${job.value.progress}%)` : tr('Waiting in the queue');
});

// Selecting and trashing. Used assets can't be selected: the trash action re-checks and skips them anyway.
const selectable = computed(() => (props.page.canTrash ? props.page.assets.filter((asset) => !asset.used) : []));
const selected = ref(new Set());
const allSelected = computed(() => selectable.value.length > 0 && selectable.value.every((asset) => selected.value.has(asset.id)));

function toggle(id, checked) {
    const next = new Set(selected.value);
    checked ? next.add(id) : next.delete(id);
    selected.value = next;
}

function toggleAll(checked) {
    selected.value = new Set(checked ? selectable.value.map((asset) => asset.id) : []);
}

function formatSize(bytes) {
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let unit = 0;
    while (bytes >= 1024 && unit < units.length - 1) {
        bytes /= 1024;
        unit++;
    }
    return `${bytes.toFixed(unit ? 1 : 0)} ${units[unit]}`;
}

const trashing = ref(false);

function trashSelected() {
    const assets = props.page.assets.filter((asset) => selected.value.has(asset.id));
    if (!assets.length) {
        return;
    }
    const size = formatSize(assets.reduce((sum, asset) => sum + asset.size, 0));
    const message = props.page.restorable
        ? tr('Move {count, plural, =1{# asset} other{# assets}} ({size}) to the trash? You can restore them from the trash until Craft purges it.', { count: assets.length, size })
        : tr('Move {count, plural, =1{# asset} other{# assets}} ({size}) to the trash? Their files are deleted, and they can’t be restored.', { count: assets.length, size });
    if (!confirm(message)) {
        return;
    }
    trashing.value = true;
    router.post(
        props.page.urls.trash,
        { ids: assets.map((asset) => asset.id) },
        { preserveScroll: true, onFinish: () => (trashing.value = false) },
    );
}

const columns = computed(() => [
    { key: 'filename', label: tr('Filename'), wrap: true },
    { key: 'volume', label: tr('Volume / folder'), wrap: true },
    { key: 'kind', label: tr('Kind') },
    { key: 'size', label: tr('Size') },
    { key: 'dateCreated', label: tr('Uploaded') },
]);

// ICU plurals end in `}}`, which a template would read as the end of an interpolation
const summaryText = computed(() =>
    tr('{count, plural, =1{# unused asset} other{# unused assets}}, {size} reclaimable.', { count: props.page.summary.count, size: props.page.summary.size }),
);
const pageText = computed(() =>
    tr('Page {page} of {pages} ({count, plural, =1{# asset} other{# assets}})', {
        page: props.page.pagination.page,
        pages: props.page.pagination.pages,
        count: props.page.pagination.total,
    }),
);

const emptyMessage = computed(() => {
    if (props.page.tab === 'largest') {
        return tr('No assets found.');
    }
    return props.page.summary.time ? tr('No unused assets found.') : tr('Run a scan to find unused assets.');
});
</script>

<template>
    <div class="janitor">
        <div class="janitor-status">
            <div class="janitor-status-text" role="status" aria-live="polite">
                <craft-callout v-if="scanStopped" variant="danger">
                    {{ tr('The scan stopped without finishing. Check Utilities → Queue Manager.') }}
                </craft-callout>
                <craft-callout v-else-if="job" variant="info">
                    <strong>{{ tr('Scan in progress') }}</strong> · {{ jobLabel }}. {{ tr('This page reloads when it’s done.') }}
                </craft-callout>
                <craft-callout v-else-if="!page.summary.time" variant="warning">
                    <strong>{{ tr('No scan yet.') }}</strong> {{ tr('Run a scan to find unused assets.') }}
                </craft-callout>
                <craft-callout v-else-if="page.summary.stale" variant="warning">
                    <strong>{{ tr('Last scan {ago} ({date}).', { ago: page.summary.ago, date: page.summary.date }) }}</strong>
                    {{ tr('Uploads and edits since then aren’t reflected: run a new scan before trashing anything.') }}
                </craft-callout>
                <p v-else-if="page.summary.duration !== null && page.summary.duration < 1">
                    {{ tr('Last scan {ago} ({date}, took less than a second).', { ago: page.summary.ago, date: page.summary.date }) }}
                </p>
                <p v-else-if="page.summary.duration !== null">
                    {{ tr('Last scan {ago} ({date}, took {duration}s).', { ago: page.summary.ago, date: page.summary.date, duration: page.summary.duration }) }}
                </p>
                <p v-else>{{ tr('Last scan {ago} ({date}).', { ago: page.summary.ago, date: page.summary.date }) }}</p>

                <p v-if="page.summary.time">
                    <strong>{{ summaryText }}</strong>
                </p>
            </div>
            <craft-button type="button" variant="accent" :disabled.prop="!!job || scanning" :loading.prop="scanning" @click="scanNow">
                {{ tr('Scan now') }}
            </craft-button>
        </div>

        <nav class="janitor-tabs" :aria-label="tr('Janitor')">
            <craft-button-group role="group" :value.prop="page.tab">
                <craft-button
                    v-for="tab in [{ key: 'unused', label: tr('Unused') }, { key: 'largest', label: tr('Largest') }]"
                    :key="tab.key"
                    type="button"
                    :value="tab.key"
                    :active.prop="page.tab === tab.key"
                    :aria-pressed="page.tab === tab.key ? 'true' : 'false'"
                    @click="page.tab !== tab.key && visit({ tab: tab.key })"
                >
                    {{ tab.label }}
                </craft-button>
            </craft-button-group>
        </nav>

        <form class="janitor-filters" @submit.prevent="applyFilters">
            <label>
                <span class="sr-only">{{ tr('Volume') }}</span>
                <select v-model="volume" class="janitor-select">
                    <option value="">{{ tr('All volumes') }}</option>
                    <option v-for="option in page.volumes" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </label>
            <label>
                <span class="sr-only">{{ tr('File kind') }}</span>
                <select v-model="kind" class="janitor-select">
                    <option value="">{{ tr('All kinds') }}</option>
                    <option v-for="option in page.kinds" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </label>
            <label class="janitor-older-than">
                {{ tr('Older than') }}
                <input v-model="olderThan" type="number" min="0" class="janitor-input" />
                {{ tr('days') }}
            </label>
            <label v-if="page.tab === 'largest'" class="janitor-checkbox">
                <input v-model="unusedOnly" type="checkbox" />
                {{ tr('Unused only') }}
            </label>
            <craft-button type="submit">{{ tr('Filter') }}</craft-button>
        </form>

        <craft-callout v-if="page.canTrash && !page.restorable" variant="warning">
            {{ tr('Trashing deletes the files right away: this site has no trash disk, so trashed assets can’t be restored. Set `trashDisk` in the `assets` config to keep their files until the trash is purged.') }}
        </craft-callout>

        <p v-if="!page.assets.length" class="zilch janitor-empty">{{ emptyMessage }}</p>

        <template v-else>
            <div class="janitor-table-wrap">
                <table class="cp-table janitor-table">
                    <thead>
                        <tr>
                            <th v-if="page.canTrash" class="janitor-thin">
                                <input
                                    type="checkbox"
                                    :checked="allSelected"
                                    :disabled="!selectable.length"
                                    :aria-label="tr('Select all')"
                                    @change="toggleAll($event.target.checked)"
                                />
                            </th>
                            <th v-for="column in columns" :key="column.key" :class="{ 'janitor-wrap': column.wrap }" :aria-sort="ariaSort(column.key)">
                                <button type="button" class="janitor-sort" @click="sortBy(column.key)">{{ column.label }}{{ sortIndicator(column.key) }}</button>
                            </th>
                            <th v-if="page.tab === 'largest'">{{ tr('Usage') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="asset in page.assets" :key="asset.id">
                            <td v-if="page.canTrash" class="janitor-thin">
                                <input
                                    v-if="!asset.used"
                                    type="checkbox"
                                    :checked="selected.has(asset.id)"
                                    :aria-label="tr('Select {filename}', { filename: asset.filename })"
                                    @change="toggle(asset.id, $event.target.checked)"
                                />
                            </td>
                            <td class="janitor-wrap"><a :href="asset.url">{{ asset.filename }}</a></td>
                            <td class="janitor-wrap">{{ asset.location }}</td>
                            <td>{{ asset.kind }}</td>
                            <td>{{ asset.sizeLabel }}</td>
                            <td>{{ asset.uploaded }}</td>
                            <td v-if="page.tab === 'largest'" class="janitor-usage">
                                <template v-if="asset.used">
                                    <craft-badge fill="success">{{ tr('Used') }}</craft-badge>
                                    <UsageList v-if="asset.usages.length" class="janitor-usages" :items="asset.usages" :more="asset.moreUsages" />
                                    <p v-else class="janitor-usages text-quiet">{{ tr('Used, according to custom code on this site.') }}</p>
                                </template>
                                <craft-badge v-else fill="orange">{{ tr('Unused') }}</craft-badge>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="janitor-footer">
                <div>
                    <craft-button v-if="page.canTrash" type="button" :disabled.prop="!selected.size || trashing" :loading.prop="trashing" @click="trashSelected">
                        {{ tr('Move selected to trash') }}
                    </craft-button>
                </div>
                <div class="janitor-pagination">
                    <craft-button v-if="page.pagination.page > 1" type="button" @click="goToPage(page.pagination.page - 1)">{{ tr('Previous') }}</craft-button>
                    <span>{{ pageText }}</span>
                    <craft-button v-if="page.pagination.page < page.pagination.pages" type="button" @click="goToPage(page.pagination.page + 1)">{{ tr('Next') }}</craft-button>
                </div>
            </div>
        </template>
    </div>
</template>

<style scoped>
.janitor {
    display: grid;
    gap: var(--c-spacing-lg, 16px);
}
.janitor p {
    margin: 0;
}
.janitor-status {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 24px;
}
.janitor-status-text {
    display: grid;
    gap: 4px;
}
.janitor-filters,
.janitor-older-than,
.janitor-checkbox,
.janitor-footer,
.janitor-pagination {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--c-spacing-sm, 8px);
}
.janitor-footer {
    justify-content: space-between;
}
.janitor-select,
.janitor-input {
    min-height: var(--c-size-control-md, 34px);
    padding-inline: var(--c-spacing-sm, 8px);
    border: 1px solid var(--c-color-neutral-border-normal);
    border-radius: var(--c-radius-sm, 4px);
    background: var(--c-surface-form, #fff);
    color: inherit;
    font: inherit;
}
.janitor-input {
    width: 6em;
}
.janitor-table-wrap {
    overflow-x: auto;
    border: 1px solid var(--c-color-neutral-border-quiet);
    border-radius: var(--c-radius-sm, 4px);
}
.janitor-table {
    table-layout: auto;
}
.janitor-table td {
    vertical-align: top;
    height: auto;
}
.janitor-table th,
.janitor-table td {
    width: auto;
}
.janitor-table .janitor-wrap {
    white-space: normal;
    overflow-wrap: anywhere;
    min-width: 10em;
}
.janitor-thin {
    width: 0.01% !important;
}
.janitor-sort {
    all: unset;
    cursor: pointer;
    font-weight: inherit;
}
.janitor-sort:focus-visible {
    outline: 2px solid var(--c-focus-outline-color, currentColor);
    outline-offset: 2px;
}
.janitor-usage {
    min-width: 16em;
    white-space: normal;
}
.janitor-usages {
    margin-top: 6px;
    font-size: var(--c-text-sm);
}
.janitor-empty {
    padding: var(--c-spacing-xl, 24px) 0;
}
</style>
