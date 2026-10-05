<script setup>
// Fulfillment by Amazon inventory, as Amazon last reported it. Shown for
// awareness: these units are in Amazon's fulfillment centres and change
// Inventoros stock only when the connection reconciles them into its own
// FBA warehouse.
import { ref } from 'vue';
import { t } from '../i18n.js';
import { ago, mappingVariant, withQuery } from '../lib/shared.js';
import AmazonNav from '../components/AmazonNav.vue';

const {
    layouts: { AppLayout },
    Inertia: { Head, Link, router },
    ui: { PageHeader, Card, StatTile, Badge, Button },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Amazon FBA inventory' },
    connections: { type: Array, default: () => [] },
    connection: { type: Object, default: null },
    search: { type: String, default: '' },
    rows: { type: Array, default: () => [] },
    totals: { type: Object, default: null },
    pagination: { type: Object, default: () => ({ page: 1, perPage: 50, total: 0 }) },
    canManage: { type: Boolean, default: false },
    urls: { type: Object, required: true },
});

const query = ref(props.search);
const go = (params) => router.get(withQuery(window.location.href, { page: null, ...params }), {}, { preserveScroll: true });
const totalPages = () => Math.max(1, Math.ceil(props.pagination.total / props.pagination.perPage));
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="amazon-page">
            <PageHeader :title="t('fba.title')" :description="t('fba.description')" />

            <AmazonNav :urls="urls" current="fba" :connection="connection?.id ?? null" />

            <Card v-if="!connection">
                <p class="amazon-empty">{{ t('mappings.noAccount') }}</p>
            </Card>

            <template v-else>
                <div class="amazon-spread">
                    <div class="amazon-row">
                        <label v-if="connections.length > 1" class="amazon-row">
                            <span class="amazon-label">{{ t('mappings.account') }}</span>
                            <select class="amazon-select" :value="connection.id" @change="go({ connection: $event.target.value, search: null })">
                                <option v-for="item in connections" :key="item.id" :value="item.id">{{ item.name }} ({{ item.seller_id }}, {{ item.region }})</option>
                            </select>
                        </label>
                        <Badge :variant="connection.settings.fba_mode === 'reconcile' ? 'info' : 'neutral'">{{ t(`fbaModes.${connection.settings.fba_mode}`) }}</Badge>
                    </div>
                    <form class="amazon-row" role="search" @submit.prevent="go({ search: query })">
                        <label class="amazon-visually-hidden" for="amazon-fba-search">{{ t('fba.search') }}</label>
                        <input id="amazon-fba-search" v-model="query" class="amazon-input amazon-input--compact" type="search" :placeholder="t('fba.search')" />
                    </form>
                </div>

                <div v-if="connection.settings.fba_mode === 'off'" class="amazon-notice">{{ t('fba.off') }}</div>
                <p v-else class="amazon-muted">{{ connection.settings.fba_mode === 'reconcile' ? t('fba.reconcileNote') : t('fba.displayNote') }}</p>

                <div v-if="totals" class="amazon-tiles">
                    <StatTile :label="t('fba.fulfillable')" :value="totals.fulfillable" :hint="t('fba.skus', { count: totals.skus })" />
                    <StatTile :label="t('fba.inbound')" :value="totals.inbound" />
                    <StatTile :label="t('fba.reserved')" :value="totals.reserved" />
                    <StatTile :label="t('fba.unfulfillable')" :value="totals.unfulfillable" :hint="totals.captured_at ? t('fba.captured', { time: ago(totals.captured_at) }) : null" />
                </div>

                <div class="amazon-table-wrap">
                    <table v-if="rows.length" class="amazon-table">
                        <thead>
                            <tr>
                                <th>{{ t('fba.sku') }}</th>
                                <th>{{ t('fba.fulfillable') }}</th>
                                <th>{{ t('fba.inbound') }}</th>
                                <th>{{ t('fba.reserved') }}</th>
                                <th>{{ t('fba.unfulfillable') }}</th>
                                <th>{{ t('mappings.inventoros') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id">
                                <td>
                                    <div>{{ row.name || row.sku }}</div>
                                    <div class="amazon-faint">
                                        <span class="amazon-mono">{{ row.sku }}</span>
                                        <span v-if="row.asin"> · ASIN <span class="amazon-mono">{{ row.asin }}</span></span>
                                        <span v-if="row.fn_sku"> · FNSKU <span class="amazon-mono">{{ row.fn_sku }}</span></span>
                                    </div>
                                </td>
                                <td>{{ row.fulfillable }}</td>
                                <td>{{ row.inbound }}</td>
                                <td>{{ row.reserved }}</td>
                                <td>{{ row.unfulfillable }}</td>
                                <td>
                                    <template v-if="row.internal">
                                        <Link v-if="row.internal.url" class="amazon-link" :href="row.internal.url">{{ row.internal.label }}</Link>
                                        <div class="amazon-faint">
                                            <span class="amazon-mono">{{ row.internal.sku }}</span>
                                            <span v-if="row.reconciled_at"> · {{ t('fba.reconciled', { time: ago(row.reconciled_at) }) }}</span>
                                        </div>
                                    </template>
                                    <Badge v-else-if="row.mapping_status" :variant="mappingVariant(row.mapping_status)">{{ t(`statuses.${row.mapping_status}`) }}</Badge>
                                    <span v-else class="amazon-faint">{{ t('mappings.none') }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="amazon-empty">{{ t('fba.empty') }}</p>
                </div>

                <div v-if="totalPages() > 1" class="amazon-row">
                    <Button size="sm" variant="secondary" :disabled="pagination.page <= 1" @click="go({ page: pagination.page - 1 })">{{ t('mappings.previous') }}</Button>
                    <span class="amazon-muted">{{ t('mappings.page', { page: pagination.page, pages: totalPages() }) }}</span>
                    <Button size="sm" variant="secondary" :disabled="pagination.page >= totalPages()" @click="go({ page: pagination.page + 1 })">{{ t('mappings.next') }}</Button>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
