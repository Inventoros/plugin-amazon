<script setup>
// Sync history, errors and warnings, and failed work to retry or dismiss.
import { t } from '../i18n.js';
import { action, ago, levelVariant, post, runVariant, stateVariant, when, withQuery } from '../lib/shared.js';
import AmazonNav from '../components/AmazonNav.vue';

const {
    layouts: { AppLayout },
    Inertia: { Head, Link, router },
    ui: { PageHeader, Card, StatTile, Badge, Button },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Amazon sync activity' },
    connections: { type: Array, default: () => [] },
    connection: { type: Object, default: null },
    health: { type: Object, default: null },
    tab: { type: String, default: 'runs' },
    runs: { type: Array, default: () => [] },
    run: { type: Object, default: null },
    logs: { type: Array, default: () => [] },
    deadLetters: { type: Array, default: () => [] },
    shipments: { type: Array, default: () => [] },
    pagination: { type: Object, default: () => ({ page: 1, perPage: 50, total: 0 }) },
    canManage: { type: Boolean, default: false },
    urls: { type: Object, required: true },
});

const tabs = [
    ['runs', 'activity.runs'],
    ['errors', 'activity.errors'],
    ['failed', 'activity.failed'],
    ['shipments', 'activity.shipments'],
];

const shipmentVariant = (status) =>
    ({ confirmed: 'success', pending: 'info', sending: 'info', skipped: 'warning', failed: 'danger' })[status] || 'neutral';
const retryShipment = (row) => post(action(props.urls, `shipments/${row.id}/retry`));

const go = (params) => router.get(withQuery(window.location.href, { page: null, ...params }), {}, { preserveScroll: true });
const totalPages = () => Math.max(1, Math.ceil(props.pagination.total / props.pagination.perPage));
const retry = (letter) => post(action(props.urls, `failed/${letter.id}/retry`));
const dismiss = (letter) => post(action(props.urls, `failed/${letter.id}/dismiss`));
const resource = (value) => (['listings', 'inventory', 'fba', 'orders'].includes(value) ? t(`resources.${value}`) : value);
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="amazon-page">
            <PageHeader :title="t('activity.title')" :description="t('activity.description')" />

            <AmazonNav :urls="urls" current="activity" :connection="connection?.id ?? null" />

            <Card v-if="!connection">
                <p class="amazon-empty">{{ t('mappings.noAccount') }}</p>
            </Card>

            <template v-else>
                <div class="amazon-spread">
                    <div class="amazon-row">
                        <label v-if="connections.length > 1" class="amazon-row">
                            <span class="amazon-label">{{ t('mappings.account') }}</span>
                            <select class="amazon-select" :value="connection.id" @change="go({ connection: $event.target.value, run: null })">
                                <option v-for="item in connections" :key="item.id" :value="item.id">{{ item.name }} ({{ item.seller_id }}, {{ item.region }})</option>
                            </select>
                        </label>
                        <span class="amazon-mono">{{ connection.seller_id }}</span>
                        <Badge v-if="health" :variant="stateVariant(health.state)" dot>{{ t(`states.${health.state}`) }}</Badge>
                    </div>
                </div>

                <div v-if="health" class="amazon-tiles">
                    <StatTile :label="t('health.lastSync')" :value="health.last_sync_at ? ago(health.last_sync_at) : t('health.never')" />
                    <StatTile :label="t('health.queue')" :value="health.queue_depth" :hint="t('health.queueHint', health.queue)" />
                    <StatTile :label="t('health.errorRate')" :value="`${health.error_rate}%`" :hint="t('health.errorRateHint', { failed: health.failed_runs_24h, total: health.runs_24h })" />
                    <StatTile :label="t('health.failed')" :value="health.open_dead_letters" />
                </div>

                <div class="amazon-chips" role="tablist">
                    <Link
                        v-for="[value, label] in tabs"
                        :key="value"
                        class="amazon-chip"
                        role="tab"
                        :aria-current="tab === value ? 'true' : null"
                        :href="withQuery(urls.activity, { connection: connection.id, tab: value })"
                        preserve-scroll
                    >
                        {{ t(label) }}<span v-if="value === 'failed' && health?.open_dead_letters"> ({{ health.open_dead_letters }})</span>
                    </Link>
                </div>

                <div v-if="tab === 'runs'" class="amazon-table-wrap">
                    <table v-if="runs.length" class="amazon-table">
                        <thead>
                            <tr>
                                <th>{{ t('activity.when') }}</th>
                                <th>{{ t('activity.type') }}</th>
                                <th>{{ t('activity.resource') }}</th>
                                <th>{{ t('activity.result') }}</th>
                                <th>{{ t('activity.counts') }}</th>
                                <th>{{ t('activity.details') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in runs" :key="item.id" :class="{ 'amazon-selected': run && run.id === item.id }">
                                <td class="amazon-nowrap">{{ when(item.started_at) }}</td>
                                <td>{{ item.type }} <span class="amazon-faint">· {{ item.trigger }}</span></td>
                                <td>{{ resource(item.resource) }}</td>
                                <td>
                                    <Badge :variant="runVariant(item.status)">{{ t(`runStatus.${item.status}`) }}</Badge>
                                    <div v-if="item.error_summary" class="amazon-error">{{ item.error_summary }}</div>
                                </td>
                                <td class="amazon-muted">{{ t('activity.countsValue', item) }}</td>
                                <td>
                                    <Link
                                        class="amazon-link"
                                        :href="withQuery(urls.activity, { connection: connection.id, tab: 'runs', page: pagination.page, run: run && run.id === item.id ? null : item.id })"
                                        preserve-scroll
                                    >
                                        {{ run && run.id === item.id ? t('activity.hideDetails') : t('activity.details') }}
                                    </Link>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="amazon-empty">{{ t('activity.noRuns') }}</p>
                </div>

                <Card v-if="tab === 'runs' && run">
                    <div class="amazon-page">
                        <h2 class="amazon-title">{{ t('activity.runLog') }} #{{ run.id }}</h2>
                        <div class="amazon-table-wrap">
                            <table v-if="run.logs.length" class="amazon-table">
                                <tbody>
                                    <tr v-for="log in run.logs" :key="log.id">
                                        <td class="amazon-nowrap"><Badge :variant="levelVariant(log.level)" size="sm">{{ t(`levels.${log.level}`) }}</Badge></td>
                                        <td>{{ log.message }}</td>
                                        <td class="amazon-faint amazon-nowrap">{{ when(log.created_at) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                            <p v-else class="amazon-empty">{{ t('activity.noErrors') }}</p>
                        </div>
                    </div>
                </Card>

                <div v-if="tab === 'errors'" class="amazon-table-wrap">
                    <table v-if="logs.length" class="amazon-table">
                        <thead>
                            <tr>
                                <th>{{ t('activity.when') }}</th>
                                <th>{{ t('activity.result') }}</th>
                                <th>{{ t('activity.message') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="log in logs" :key="log.id">
                                <td class="amazon-nowrap">{{ when(log.created_at) }}</td>
                                <td><Badge :variant="levelVariant(log.level)">{{ t(`levels.${log.level}`) }}</Badge></td>
                                <td>
                                    {{ log.message }}
                                    <div v-if="log.external_id" class="amazon-faint amazon-mono">{{ log.entity }} #{{ log.external_id }}</div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="amazon-empty">{{ t('activity.noErrors') }}</p>
                </div>

                <div v-if="tab === 'failed'" class="amazon-table-wrap">
                    <table v-if="deadLetters.length" class="amazon-table">
                        <thead>
                            <tr>
                                <th>{{ t('activity.when') }}</th>
                                <th>{{ t('activity.kind') }}</th>
                                <th>{{ t('activity.error') }}</th>
                                <th>{{ t('activity.attempts') }}</th>
                                <th v-if="canManage">{{ t('mappings.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="letter in deadLetters" :key="letter.id">
                                <td class="amazon-nowrap">{{ when(letter.failed_at) }}</td>
                                <td>{{ letter.kind }}<div v-if="letter.reference" class="amazon-faint">{{ letter.reference }}</div></td>
                                <td>{{ letter.error }}</td>
                                <td>{{ letter.attempts }}</td>
                                <td v-if="canManage">
                                    <div class="amazon-row">
                                        <Button size="xs" @click="retry(letter)">{{ t('activity.retry') }}</Button>
                                        <Button size="xs" variant="ghost" @click="dismiss(letter)">{{ t('activity.dismiss') }}</Button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="amazon-empty">{{ t('activity.noFailed') }}</p>
                </div>

                <p v-if="tab === 'shipments'" class="amazon-muted">{{ t('activity.shipmentsHint') }}</p>

                <div v-if="tab === 'shipments'" class="amazon-table-wrap">
                    <table v-if="shipments.length" class="amazon-table">
                        <thead>
                            <tr>
                                <th>{{ t('activity.amazonOrder') }}</th>
                                <th>{{ t('activity.order') }}</th>
                                <th>{{ t('activity.result') }}</th>
                                <th>{{ t('activity.tracking') }}</th>
                                <th>{{ t('activity.attempts') }}</th>
                                <th v-if="canManage">{{ t('mappings.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in shipments" :key="row.id">
                                <td class="amazon-mono">{{ row.amazon_order_id }}</td>
                                <td><Link class="amazon-link" :href="row.order_url">{{ row.order_number || `#${row.shipment_id}` }}</Link></td>
                                <td>
                                    <Badge :variant="shipmentVariant(row.status)">{{ t(`shipmentStatus.${row.status}`) }}</Badge>
                                    <div v-if="row.confirmed_at" class="amazon-faint">{{ when(row.confirmed_at) }}</div>
                                    <div v-if="row.error && row.status !== 'confirmed'" class="amazon-error">{{ row.error }}</div>
                                </td>
                                <td>
                                    <span v-if="row.tracking_number" class="amazon-mono">{{ row.tracking_number }}</span>
                                    <span v-if="row.carrier" class="amazon-faint"> · {{ row.carrier }}</span>
                                </td>
                                <td>{{ row.attempts }}</td>
                                <td v-if="canManage">
                                    <Button v-if="['failed', 'skipped', 'pending'].includes(row.status)" size="xs" @click="retryShipment(row)">{{ t('activity.retry') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="amazon-empty">{{ t('activity.noShipments') }}</p>
                </div>

                <div v-if="totalPages() > 1" class="amazon-row">
                    <Button size="sm" variant="secondary" :disabled="pagination.page <= 1" @click="go({ page: pagination.page - 1, run: null })">{{ t('mappings.previous') }}</Button>
                    <span class="amazon-muted">{{ t('mappings.page', { page: pagination.page, pages: totalPages() }) }}</span>
                    <Button size="sm" variant="secondary" :disabled="pagination.page >= totalPages()" @click="go({ page: pagination.page + 1, run: null })">{{ t('mappings.next') }}</Button>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
