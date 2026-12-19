import { defineAsyncComponent } from 'vue';
import { t } from '@craftcms/cp';

window.Cp.booting((cp) => {
    // Utilities → Janitor: JanitorUtility::contentHtml() renders <JanitorUtility :page="…">
    cp.$components.register('JanitorUtility', () => import('./JanitorUtility.vue'));

    // "Used in" in the asset editor's details, for the assets Janitor adds a usage URL to (Janitor::boot())
    cp.$elementDetailsPanels.register({
        id: 'janitor-usage',
        label: t('Used in', {}, 'janitor'),
        icon: 'broom',
        order: 30,
        component: defineAsyncComponent(() => import('./UsagePanel.vue')),
        visible: (payload) => !!payload?.janitor?.usageUrl,
        props: ({ payload, active }) => ({ url: payload.janitor.usageUrl, active }),
    });
});
