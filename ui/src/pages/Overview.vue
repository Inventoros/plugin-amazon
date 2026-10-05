<script setup>
// Connected Amazon seller accounts: health, settings, syncs, and
// connecting a new account.
import { ref } from 'vue';
import { t } from '../i18n.js';
import { action, ago, post, stateVariant, when } from '../lib/shared.js';
import AmazonNav from '../components/AmazonNav.vue';
import ConnectionForm from '../components/ConnectionForm.vue';

const {
    layouts: { AppLayout },
    Inertia: { Head, Link },
    ui: { PageHeader, Card, StatTile, Badge, Button },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Amazon' },
    connections: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
    regions: { type: Array, default: () => [] },
    defaults: { type: Object, default: () => ({}) },
    importableStatuses: { type: Array, default: () => [] },
    fbaModes: { type: Array, default: () => [] },
    warehouses: { type: Array, default: () => [] },
    urls: { type: Object, required: true },
});

const adding = ref(props.connections.length === 0);
const editing = ref(null);

const resources = ['listings', 'inventory', 'fba', 'orders'];

const canSync = (connection) => ['healthy', 'degraded'].includes(connection.health.state);
const sync = (connection, resource, mode = 'manual') => post(action(props.urls, `connections/${connection.id}/sync`), { resource, mode });
const test = (connection) => post(action(props.urls, `connections/${connection.id}/test`));
const resume = (connection) => post(action(props.urls, `connections/${connection.id}/resume`));
const disconnect = (connection) => {
    if (window.confirm(t('connection.confirmDisconnect', { name: connection.name }))) {
        post(action(props.urls, `connections/${connection.id}/delete`), {}, { preserveState: false });
    }
};
const warehouseNames = (ids) => props.warehouses.filter((w) => ids.includes(w.id)).map((w) => w.name).join(', ');
const warehouseName = (id) => props.warehouses.find((w) => w.id === id)?.name ?? '?';
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="amazon-page">
            <PageHeader :title="t('overview.title')" :description="t('overview.description')">
                <template #actions>
                    <Button v-if="canManage && connections.length && !adding" variant="default" @click="adding = true">{{ t('overview.connectAnother') }}</Button>
                </template>
            </PageHeader>

            <AmazonNav :urls="urls" current="overview" />

            <Card v-if="adding && canManage">
                <div class="amazon-page">
                    <div>
                        <h2 class="amazon-title">{{ t('overview.connect') }}</h2>
                        <p class="amazon-muted">{{ t('overview.setupHint') }}</p>
                    </div>
                    <ConnectionForm
                        :action="urls.connections"
                        :defaults="defaults"
                        :regions="regions"
                        :warehouses="warehouses"
                        :statuses="importableStatuses"
                        :fba-modes="fbaModes"
                        @done="adding = false"
                    />
                </div>
            </Card>

            <Card v-if="!connections.length && !adding">
                <p class="amazon-empty">{{ canManage ? t('overview.empty') : t('overview.emptyReadOnly') }}</p>
            </Card>

            <Card v-for="connection in connections" :key="connection.id">
                <div class="amazon-page">
                    <div class="amazon-spread">
                        <div>
                            <div class="amazon-row">
                                <h2 class="amazon-title">{{ connection.name }}</h2>
                                <Badge :variant="stateVariant(connection.health.state)" dot>{{ t(`states.${connection.health.state}`) }}</Badge>
                            </div>
                            <p class="amazon-muted">
                                <span class="amazon-mono">{{ connection.seller_id }}</span>
                                <span> · {{ connection.region_name }}</span>
                                <span v-if="connection.currency"> · {{ connection.currency }}</span>
                            </p>
                            <p class="amazon-faint">
                                {{ t('overview.marketplaces', { list: connection.marketplaces.map((m) => m.name).join(', ') }) }}
                                <span v-if="connection.last_tested_at"> · {{ t('connection.lastTested', { time: ago(connection.last_tested_at) }) }}</span>
                            </p>
                        </div>
                        <div v-if="canManage" class="amazon-row">
                            <Button variant="secondary" size="sm" @click="test(connection)">{{ t('connection.test') }}</Button>
                            <Button variant="secondary" size="sm" @click="editing = editing === connection.id ? null : connection.id">{{ t('connection.edit') }}</Button>
                            <Button variant="ghost" size="sm" @click="disconnect(connection)">{{ t('connection.disconnect') }}</Button>
                        </div>
                    </div>

                    <div class="amazon-tiles">
                        <StatTile
                            :label="t('health.lastSync')"
                            :value="connection.health.last_sync_at ? ago(connection.health.last_sync_at) : t('health.never')"
                            :hint="connection.health.last_sync_status ? t(`runStatus.${connection.health.last_sync_status}`) : null"
                        />
                        <StatTile :label="t('health.queue')" :value="connection.health.queue_depth" :hint="t('health.queueHint', connection.health.queue)" />
                        <StatTile
                            :label="t('health.errorRate')"
                            :value="`${connection.health.error_rate}%`"
                            :hint="t('health.errorRateHint', { failed: connection.health.failed_runs_24h, total: connection.health.runs_24h })"
                        />
                        <StatTile :label="t('health.failed')" :value="connection.health.open_dead_letters" :hint="t('health.failedHint')" />
                        <StatTile :label="t('health.review')" :value="connection.review" :hint="t('health.reviewHint')" />
                        <StatTile :label="t('health.shipments')" :value="connection.shipments_waiting" :hint="t('health.shipmentsHint')" />
                        <StatTile
                            v-if="connection.settings.fba_mode !== 'off'"
                            :label="t('health.fba')"
                            :value="connection.fba.fulfillable"
                            :hint="t('health.fbaHint', { skus: connection.fba.skus, inbound: connection.fba.inbound })"
                        />
                    </div>

                    <div v-if="connection.health.paused_until" class="amazon-notice amazon-spread">
                        <span>{{ t('connection.pausedUntil', { time: when(connection.health.paused_until) }) }}</span>
                        <Button v-if="canManage" size="sm" variant="secondary" @click="resume(connection)">{{ t('connection.resume') }}</Button>
                    </div>

                    <div v-if="connection.health.last_error && connection.health.state !== 'healthy'" class="amazon-notice amazon-notice--danger">
                        <strong>{{ t('connection.lastError') }}:</strong> {{ connection.health.last_error }}
                    </div>

                    <div class="amazon-form">
                        <div class="amazon-field">
                            <span class="amazon-label">{{ t('connection.credentials') }}</span>
                            <span>{{ connection.has_client_id && connection.has_client_secret && connection.has_refresh_token ? t('connection.credentialsSet') : t('connection.credentialsMissing') }}</span>
                            <span class="amazon-faint">{{ t('connection.noWebhooks') }}</span>
                        </div>
                        <div class="amazon-field">
                            <span class="amazon-label">{{ t('connection.stock') }}</span>
                            <span>{{ connection.settings.push_stock ? (connection.settings.stock_warehouses.length ? t('connection.stockScope', { warehouses: warehouseNames(connection.settings.stock_warehouses) }) : t('connection.stockScopeAll')) : t('connection.stockOff') }}</span>
                            <span v-if="connection.settings.push_stock && connection.settings.stock_buffer" class="amazon-faint">{{ t('connection.buffer', { count: connection.settings.stock_buffer }) }}</span>
                            <span class="amazon-faint">
                                {{ connection.settings.fba_mode === 'reconcile' ? t('connection.fbaReconcile', { warehouse: warehouseName(connection.settings.fba_warehouse_id) }) : t(`fbaModes.${connection.settings.fba_mode}`) }}
                            </span>
                        </div>
                    </div>

                    <div v-if="canManage" class="amazon-field">
                        <span class="amazon-label">{{ t('connection.sync') }}</span>
                        <div class="amazon-row">
                            <Button size="sm" :disabled="!canSync(connection)" @click="sync(connection, 'all', 'initial')">{{ t('connection.initialSync') }}</Button>
                            <Button
                                v-for="resource in resources"
                                :key="resource"
                                size="sm"
                                variant="outline"
                                :disabled="!canSync(connection)"
                                @click="sync(connection, resource)"
                            >
                                {{ t('connection.resync', { resource: t(`resources.${resource}`) }) }}
                            </Button>
                            <Link class="amazon-link amazon-muted" :href="`${urls.mappings}?connection=${connection.id}`">{{ t('nav.mappings') }}</Link>
                            <Link class="amazon-link amazon-muted" :href="`${urls.activity}?connection=${connection.id}`">{{ t('nav.activity') }}</Link>
                        </div>
                    </div>

                    <ConnectionForm
                        v-if="editing === connection.id"
                        :action="`${urls.actions}/connections/${connection.id}`"
                        :connection="connection"
                        :regions="regions"
                        :warehouses="warehouses"
                        :statuses="importableStatuses"
                        :fba-modes="fbaModes"
                        @done="editing = null"
                    />
                </div>
            </Card>
        </div>
    </AppLayout>
</template>
