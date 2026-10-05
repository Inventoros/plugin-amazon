<script setup>
// Review and change which Amazon seller SKU stands for which Inventoros
// product or variant, and see which Amazon orders were imported.
import { reactive, ref } from 'vue';
import { t } from '../i18n.js';
import { action, ago, mappingVariant, post, withQuery } from '../lib/shared.js';
import AmazonNav from '../components/AmazonNav.vue';

const {
    layouts: { AppLayout },
    Inertia: { Head, Link, router },
    ui: { PageHeader, Card, Badge, Button },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Amazon mappings' },
    connections: { type: Array, default: () => [] },
    connection: { type: Object, default: null },
    entity: { type: String, default: 'listing' },
    status: { type: String, default: null },
    search: { type: String, default: '' },
    rows: { type: Array, default: () => [] },
    counts: { type: Object, default: () => ({}) },
    pagination: { type: Object, default: () => ({ page: 1, perPage: 50, total: 0 }) },
    canManage: { type: Boolean, default: false },
    urls: { type: Object, required: true },
});

const entities = [
    ['listing', 'mappings.listings'],
    ['fba_listing', 'mappings.fbaListings'],
    ['order', 'mappings.orders'],
];
const statuses = ['conflict', 'suggested', 'unmatched', 'pending', 'mapped', 'ignored'];

const query = ref(props.search);
const skus = reactive({});
const errors = reactive({});

const isListing = (row) => row.entity === 'listing' || row.entity === 'fba_listing';
const go = (params) => router.get(withQuery(window.location.href, { page: null, ...params }), {}, { preserveScroll: true });
const totalPages = () => Math.max(1, Math.ceil(props.pagination.total / props.pagination.perPage));
const total = () => Object.values(props.counts).reduce((sum, count) => sum + count, 0);

const run = (row, verb, data = {}) =>
    post(action(props.urls, `mappings/${row.id}/${verb}`), data, {
        onError: (bag) => {
            errors[row.id] = Object.values(bag)[0];
        },
        onSuccess: () => {
            delete errors[row.id];
        },
    });

const link = (row) => run(row, 'link', { sku: skus[row.id] ?? '' });
const confirmAll = () => post(action(props.urls, `connections/${props.connection.id}/confirm-all`));
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="amazon-page">
            <PageHeader :title="t('mappings.title')" :description="t('mappings.description')">
                <template #actions>
                    <Button v-if="canManage && connection && entity !== 'order' && counts.suggested" @click="confirmAll">
                        {{ t('mappings.confirmAll') }} ({{ counts.suggested }})
                    </Button>
                </template>
            </PageHeader>

            <AmazonNav :urls="urls" current="mappings" :connection="connection?.id ?? null" />

            <Card v-if="!connection">
                <p class="amazon-empty">{{ t('mappings.noAccount') }}</p>
            </Card>

            <template v-else>
                <div class="amazon-spread">
                    <div class="amazon-row">
                        <label v-if="connections.length > 1" class="amazon-row">
                            <span class="amazon-label">{{ t('mappings.account') }}</span>
                            <select class="amazon-select" :value="connection.id" @change="go({ connection: $event.target.value, status: null, search: null })">
                                <option v-for="item in connections" :key="item.id" :value="item.id">{{ item.name }} ({{ item.seller_id }}, {{ item.region }})</option>
                            </select>
                        </label>
                        <div class="amazon-chips" role="tablist">
                            <Link
                                v-for="[value, label] in entities"
                                :key="value"
                                class="amazon-chip"
                                role="tab"
                                :aria-current="entity === value ? 'true' : null"
                                :href="withQuery(urls.mappings, { connection: connection.id, entity: value })"
                                preserve-scroll
                            >
                                {{ t(label) }}
                            </Link>
                        </div>
                    </div>
                    <form class="amazon-row" role="search" @submit.prevent="go({ search: query })">
                        <label class="amazon-visually-hidden" for="amazon-map-search">{{ t('mappings.search') }}</label>
                        <input id="amazon-map-search" v-model="query" class="amazon-input amazon-input--compact" type="search" :placeholder="t('mappings.search')" />
                    </form>
                </div>

                <div class="amazon-chips">
                    <button type="button" class="amazon-chip" :aria-current="status === null ? 'true' : null" @click="go({ status: null })">
                        {{ t('mappings.all') }} ({{ total() }})
                    </button>
                    <button
                        v-for="value in statuses.filter((s) => counts[s])"
                        :key="value"
                        type="button"
                        class="amazon-chip"
                        :aria-current="status === value ? 'true' : null"
                        @click="go({ status: value })"
                    >
                        {{ t(`statuses.${value}`) }} ({{ counts[value] }})
                    </button>
                </div>

                <p class="amazon-muted">{{ t(`mappings.${entity === 'order' ? 'ordersHint' : entity === 'fba_listing' ? 'fbaListingsHint' : 'listingsHint'}`) }}</p>

                <div class="amazon-table-wrap">
                    <table v-if="rows.length" class="amazon-table">
                        <thead>
                            <tr>
                                <th>{{ t('mappings.amazon') }}</th>
                                <th>{{ t('mappings.inventoros') }}</th>
                                <th>{{ t('mappings.status') }}</th>
                                <th v-if="canManage">{{ t('mappings.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id">
                                <td>
                                    <div>{{ row.external_label || row.external_id }}</div>
                                    <div class="amazon-faint">
                                        <span class="amazon-mono">{{ row.sku || row.external_id }}</span>
                                        <span v-if="row.asin"> · ASIN <span class="amazon-mono">{{ row.asin }}</span></span>
                                        <span v-if="row.order_status"> · {{ t(`orderStatuses.${row.order_status}`) }}</span>
                                    </div>
                                    <div v-if="isListing(row)" class="amazon-faint">
                                        <template v-if="row.mfn">{{ t('mappings.mfnQuantity', { count: row.amazon_quantity ?? 0 }) }}</template>
                                        <template v-else>{{ t('mappings.fulfilledByAmazon') }}</template>
                                    </div>
                                    <div v-if="row.ignored_reason && row.status === 'ignored'" class="amazon-faint">{{ t(`mappings.ignoredReasons.${row.ignored_reason}`) }}</div>
                                </td>
                                <td>
                                    <template v-if="row.internal">
                                        <Link v-if="row.internal.url" class="amazon-link" :href="row.internal.url">{{ row.internal.label }}</Link>
                                        <span v-else>{{ row.internal.label }}</span>
                                        <div class="amazon-faint">
                                            <span v-if="row.internal.sku" class="amazon-mono">{{ row.internal.sku }}</span>
                                            <span v-if="row.internal.stock !== undefined"> · {{ t('mappings.stock', { count: row.internal.stock }) }}</span>
                                            <span v-if="row.internal.status"> · {{ row.internal.status }}</span>
                                        </div>
                                    </template>
                                    <span v-else class="amazon-faint">{{ t('mappings.none') }}</span>
                                </td>
                                <td>
                                    <Badge :variant="mappingVariant(row.status)">{{ t(`statuses.${row.status}`) }}</Badge>
                                    <div v-if="row.conflict" class="amazon-error">{{ row.conflict }}</div>
                                    <div v-if="row.synced_at" class="amazon-faint">{{ ago(row.synced_at) }}</div>
                                </td>
                                <td v-if="canManage">
                                    <div v-if="isListing(row)" class="amazon-row">
                                        <Button v-if="row.status === 'suggested'" size="xs" @click="run(row, 'confirm')">{{ t('mappings.confirm') }}</Button>
                                        <form class="amazon-row" @submit.prevent="link(row)">
                                            <label class="amazon-visually-hidden" :for="`amazon-sku-${row.id}`">{{ t('mappings.linkBySku') }}</label>
                                            <input :id="`amazon-sku-${row.id}`" v-model="skus[row.id]" class="amazon-input amazon-input--compact" :placeholder="t('mappings.linkBySku')" />
                                            <Button type="submit" size="xs" variant="secondary">{{ t('mappings.link') }}</Button>
                                        </form>
                                        <Button v-if="row.status !== 'ignored'" size="xs" variant="ghost" @click="run(row, 'ignore')">{{ t('mappings.ignore') }}</Button>
                                        <Button size="xs" variant="ghost" @click="run(row, 'reset')">{{ t('mappings.reset') }}</Button>
                                        <Button v-if="row.status === 'mapped' && row.mfn" size="xs" variant="ghost" @click="run(row, 'resync')">{{ t('mappings.pushNow') }}</Button>
                                    </div>
                                    <div v-else class="amazon-row">
                                        <Button size="xs" variant="secondary" @click="run(row, 'resync')">{{ t('mappings.resync') }}</Button>
                                    </div>
                                    <p v-if="errors[row.id]" class="amazon-error">{{ errors[row.id] }}</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="amazon-empty">{{ t('mappings.empty') }}</p>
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
