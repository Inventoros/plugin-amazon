<script setup>
// Connect an Amazon seller account, or change a connected account's
// settings. Credentials are write-only: the page never receives them, and
// blank fields keep the saved values.
import { computed } from 'vue';
import { t } from '../i18n.js';

const { useForm } = window.Inventoros.Inertia;
const { PrimaryButton, SecondaryButton } = window.Inventoros.ui;

const props = defineProps({
    action: { type: String, required: true },
    connection: { type: Object, default: null },
    defaults: { type: Object, default: () => ({}) },
    regions: { type: Array, default: () => [] },
    warehouses: { type: Array, default: () => [] },
    statuses: { type: Array, default: () => ['Unshipped', 'PartiallyShipped', 'Shipped'] },
    fbaModes: { type: Array, default: () => ['off', 'display', 'reconcile'] },
});

const emit = defineEmits(['done']);

const settings = props.connection?.settings ?? props.defaults;
const today = new Date().toISOString().slice(0, 10);
const editing = props.connection !== null;
const prefix = editing ? `amazon-conn-${props.connection.id}` : 'amazon-new';

const form = useForm({
    name: props.connection?.name ?? '',
    region: props.connection?.region ?? settings.region ?? 'NA',
    seller_id: props.connection?.seller_id ?? '',
    client_id: '',
    client_secret: '',
    refresh_token: '',
    marketplace_ids: [...(settings.marketplace_ids ?? [])],
    push_stock: settings.push_stock ?? true,
    stock_buffer: settings.stock_buffer ?? 0,
    stock_warehouses: [...(settings.stock_warehouses ?? [])],
    order_warehouse_id: settings.order_warehouse_id ?? '',
    import_orders: settings.import_orders ?? true,
    import_statuses: [...(settings.import_statuses ?? ['Unshipped', 'PartiallyShipped', 'Shipped'])],
    orders_since: settings.orders_since ?? today,
    request_pii: settings.request_pii ?? false,
    fba_mode: settings.fba_mode ?? 'display',
    fba_warehouse_id: settings.fba_warehouse_id ?? '',
    confirm_shipments: settings.confirm_shipments ?? true,
});

const marketplaces = computed(() => props.regions.find((region) => region.code === form.region)?.marketplaces ?? []);

const stockWarehouses = () => props.warehouses.filter((warehouse) => warehouse.id !== Number(form.fba_warehouse_id) || form.fba_mode !== 'reconcile');

const orderWarehouses = () =>
    form.stock_warehouses.length ? stockWarehouses().filter((warehouse) => form.stock_warehouses.includes(warehouse.id)) : stockWarehouses();

const changeRegion = () => {
    form.marketplace_ids = [];
};

const submit = () => {
    form.transform((data) => ({
        ...data,
        order_warehouse_id: data.order_warehouse_id === '' ? null : data.order_warehouse_id,
        fba_warehouse_id: data.fba_warehouse_id === '' ? null : data.fba_warehouse_id,
        stock_buffer: data.stock_buffer === '' ? 0 : data.stock_buffer,
    })).post(props.action, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('client_id', 'client_secret', 'refresh_token');
            emit('done');
        },
    });
};
</script>

<template>
    <form class="amazon-form" @submit.prevent="submit">
        <div class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-name`">{{ t('form.name') }}</label>
            <input :id="`${prefix}-name`" v-model="form.name" class="amazon-input" type="text" maxlength="120" required :placeholder="t('form.namePlaceholder')" />
            <p v-if="form.errors.name" class="amazon-error">{{ form.errors.name }}</p>
        </div>

        <div class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-region`">{{ t('form.region') }}</label>
            <select :id="`${prefix}-region`" v-model="form.region" class="amazon-select" :disabled="editing" @change="changeRegion">
                <option v-for="region in regions" :key="region.code" :value="region.code">{{ region.name }} ({{ region.code }})</option>
            </select>
            <p class="amazon-faint">{{ t('form.regionHint') }}</p>
            <p v-if="form.errors.region" class="amazon-error">{{ form.errors.region }}</p>
        </div>

        <div class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-seller`">{{ t('form.sellerId') }}</label>
            <input
                :id="`${prefix}-seller`"
                v-model="form.seller_id"
                class="amazon-input amazon-mono"
                type="text"
                autocomplete="off"
                spellcheck="false"
                placeholder="A2EXAMPLE12345"
                :disabled="editing"
                :required="!editing"
            />
            <p class="amazon-faint">{{ t('form.sellerIdHint') }}</p>
            <p v-if="form.errors.seller_id" class="amazon-error">{{ form.errors.seller_id }}</p>
        </div>

        <div class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-client`">{{ t('form.clientId') }}</label>
            <input :id="`${prefix}-client`" v-model="form.client_id" class="amazon-input" type="password" autocomplete="new-password" spellcheck="false" placeholder="amzn1.application-oa2-client..." :required="!editing" />
            <p class="amazon-faint">{{ editing ? t('form.keepSecret') : t('form.clientIdHint') }}</p>
            <p v-if="form.errors.client_id" class="amazon-error">{{ form.errors.client_id }}</p>
        </div>

        <div class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-secret`">{{ t('form.clientSecret') }}</label>
            <input :id="`${prefix}-secret`" v-model="form.client_secret" class="amazon-input" type="password" autocomplete="new-password" spellcheck="false" placeholder="amzn1.oa2-cs.v1..." :required="!editing" />
            <p class="amazon-faint">{{ editing ? t('form.keepSecret') : t('form.clientSecretHint') }}</p>
            <p v-if="form.errors.client_secret" class="amazon-error">{{ form.errors.client_secret }}</p>
        </div>

        <div class="amazon-field amazon-field--wide">
            <label class="amazon-label" :for="`${prefix}-refresh`">{{ t('form.refreshToken') }}</label>
            <input :id="`${prefix}-refresh`" v-model="form.refresh_token" class="amazon-input" type="password" autocomplete="new-password" spellcheck="false" placeholder="Atzr|..." :required="!editing" />
            <p class="amazon-faint">{{ editing ? t('form.keepSecret') : t('form.refreshTokenHint') }}</p>
            <p v-if="form.errors.refresh_token" class="amazon-error">{{ form.errors.refresh_token }}</p>
        </div>

        <fieldset class="amazon-field amazon-field--wide amazon-fieldset">
            <legend class="amazon-label">{{ t('form.marketplaces') }}</legend>
            <p class="amazon-faint">{{ t('form.marketplacesHint') }}</p>
            <div class="amazon-row">
                <label v-for="marketplace in marketplaces" :key="marketplace.id" class="amazon-check">
                    <input v-model="form.marketplace_ids" type="checkbox" :value="marketplace.id" />
                    {{ marketplace.name }} <span class="amazon-faint">({{ marketplace.country }})</span>
                </label>
            </div>
            <p v-if="form.errors.marketplace_ids" class="amazon-error">{{ form.errors.marketplace_ids }}</p>
        </fieldset>

        <div class="amazon-field">
            <label class="amazon-check">
                <input v-model="form.push_stock" type="checkbox" />
                {{ t('form.pushStock') }}
            </label>
            <p class="amazon-faint">{{ t('form.pushStockHint') }}</p>
        </div>

        <div class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-buffer`">{{ t('form.stockBuffer') }}</label>
            <input :id="`${prefix}-buffer`" v-model.number="form.stock_buffer" class="amazon-input" type="number" min="0" max="100000" :disabled="!form.push_stock" />
            <p class="amazon-faint">{{ t('form.stockBufferHint') }}</p>
            <p v-if="form.errors.stock_buffer" class="amazon-error">{{ form.errors.stock_buffer }}</p>
        </div>

        <fieldset class="amazon-field amazon-fieldset">
            <legend class="amazon-label">{{ t('form.stockWarehouses') }}</legend>
            <p class="amazon-faint">{{ t('form.stockWarehousesHint') }}</p>
            <div class="amazon-row">
                <label v-for="warehouse in stockWarehouses()" :key="warehouse.id" class="amazon-check">
                    <input v-model="form.stock_warehouses" type="checkbox" :value="warehouse.id" />
                    {{ warehouse.name }}
                </label>
            </div>
            <p v-if="!form.stock_warehouses.length" class="amazon-faint">{{ t('form.allWarehouses') }}</p>
            <p v-if="form.errors.stock_warehouses" class="amazon-error">{{ form.errors.stock_warehouses }}</p>
        </fieldset>

        <div class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-order-wh`">{{ t('form.orderWarehouse') }}</label>
            <select :id="`${prefix}-order-wh`" v-model="form.order_warehouse_id" class="amazon-select">
                <option value="">{{ t('form.orderWarehouseDefault') }}</option>
                <option v-for="warehouse in orderWarehouses()" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
            </select>
            <p v-if="form.errors.order_warehouse_id" class="amazon-error">{{ form.errors.order_warehouse_id }}</p>
        </div>

        <div class="amazon-field">
            <label class="amazon-check">
                <input v-model="form.import_orders" type="checkbox" />
                {{ t('form.importOrders') }}
            </label>
            <fieldset class="amazon-fieldset" :disabled="!form.import_orders">
                <legend class="amazon-faint">{{ t('form.importStatuses') }}</legend>
                <div class="amazon-row">
                    <label v-for="status in statuses" :key="status" class="amazon-check">
                        <input v-model="form.import_statuses" type="checkbox" :value="status" />
                        {{ t(`orderStatuses.${status}`) }}
                    </label>
                </div>
                <p class="amazon-faint">{{ t('form.pendingHint') }}</p>
            </fieldset>
        </div>

        <div class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-since`">{{ t('form.ordersSince') }}</label>
            <input :id="`${prefix}-since`" v-model="form.orders_since" class="amazon-input" type="date" :disabled="!form.import_orders" />
            <p v-if="form.errors.orders_since" class="amazon-error">{{ form.errors.orders_since }}</p>
            <label class="amazon-check">
                <input v-model="form.request_pii" type="checkbox" :disabled="!form.import_orders" />
                {{ t('form.requestPii') }}
            </label>
            <p class="amazon-faint">{{ t('form.requestPiiHint') }}</p>
        </div>

        <div class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-fba`">{{ t('form.fbaMode') }}</label>
            <select :id="`${prefix}-fba`" v-model="form.fba_mode" class="amazon-select">
                <option v-for="mode in fbaModes" :key="mode" :value="mode">{{ t(`fbaModes.${mode}`) }}</option>
            </select>
            <p class="amazon-faint">{{ t(`fbaModes.${form.fba_mode}Hint`) }}</p>
            <p v-if="form.errors.fba_mode" class="amazon-error">{{ form.errors.fba_mode }}</p>
        </div>

        <div v-if="form.fba_mode === 'reconcile'" class="amazon-field">
            <label class="amazon-label" :for="`${prefix}-fba-wh`">{{ t('form.fbaWarehouse') }}</label>
            <select :id="`${prefix}-fba-wh`" v-model="form.fba_warehouse_id" class="amazon-select" required>
                <option value="">{{ t('form.chooseWarehouse') }}</option>
                <option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
            </select>
            <p class="amazon-faint">{{ t('form.fbaWarehouseHint') }}</p>
            <p v-if="form.errors.fba_warehouse_id" class="amazon-error">{{ form.errors.fba_warehouse_id }}</p>
        </div>

        <div class="amazon-field">
            <label class="amazon-check">
                <input v-model="form.confirm_shipments" type="checkbox" />
                {{ t('form.confirmShipments') }}
            </label>
            <p class="amazon-faint">{{ t('form.confirmShipmentsHint') }}</p>
        </div>

        <div class="amazon-field amazon-field--wide">
            <div class="amazon-row">
                <PrimaryButton type="submit" :disabled="form.processing">{{ editing ? t('form.save') : t('form.saveAndTest') }}</PrimaryButton>
                <SecondaryButton type="button" @click="emit('done')">{{ t('form.cancel') }}</SecondaryButton>
            </div>
        </div>
    </form>
</template>
