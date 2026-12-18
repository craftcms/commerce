<script setup lang="ts">
  import type {UiChangeKind, UiControlPayload} from '@craftcms/cp';
  import {computed, ref} from 'vue';

  type Detail = {
    id: number | string | null;
    uid: string;
    inventoryItemId: number | string;
    supplierSku: string | null;
    quantity: number | string;
    unitCost: number | string;
  };

  type Details = Record<string, Detail>;

  type PurchaseOrderDetailsProps = {
    itemsHtml: Record<string, string>;
    options: Array<{label: string; value: string; disabled: boolean}>;
    currency: string;
    labels: {
      item: string;
      supplierSku: string;
      quantity: string;
      unitCost: string;
      lineTotal: string;
      subtotal: string;
      add: string;
      select: string;
      remove: string;
    };
  };

  const props = defineProps<{
    control: UiControlPayload<PurchaseOrderDetailsProps>;
    value: Details | Detail[] | null;
    editable: boolean;
  }>();

  const emit = defineEmits<{
    (event: 'update:value', value: Details, kind: UiChangeKind): void;
  }>();

  // An empty value arrives as `[]`, the PHP control's empty value.
  const details = computed<Details>(() =>
    Array.isArray(props.value) ? {} : {...(props.value ?? {})}
  );
  const rows = computed(() => Object.values(details.value));
  const selectedItemId = ref('');

  const money = computed(
    () =>
      new Intl.NumberFormat(undefined, {
        style: 'currency',
        currency: props.control.props.currency,
      })
  );

  function lineTotal(row: Detail): number {
    return (Number(row.quantity) || 0) * (Number(row.unitCost) || 0);
  }

  const subtotal = computed(() =>
    rows.value.reduce((sum, row) => sum + lineTotal(row), 0)
  );

  function itemHtml(row: Detail): string | null {
    return props.control.props.itemsHtml[String(row.inventoryItemId)] ?? null;
  }

  function itemLabel(row: Detail): string {
    return (
      props.control.props.options.find(
        (option) => option.value === String(row.inventoryItemId)
      )?.label ?? String(row.inventoryItemId)
    );
  }

  function set(uid: string, key: keyof Detail, event: Event): void {
    const value = (event.currentTarget as HTMLElement & {value: string}).value;

    emit(
      'update:value',
      {...details.value, [uid]: {...details.value[uid]!, [key]: value}},
      'typing'
    );
  }

  function remove(uid: string): void {
    const {[uid]: _removed, ...rest} = details.value;

    emit('update:value', rest, 'discrete');
  }

  function onItemSelected(event: Event): void {
    selectedItemId.value = String(
      (event.currentTarget as HTMLElement & {value?: string}).value ?? ''
    );
  }

  /** Adding an item that's already listed adds one more of it. */
  function add(): void {
    const inventoryItemId = selectedItemId.value;

    if (!inventoryItemId) {
      return;
    }

    const existing = rows.value.find(
      (row) => String(row.inventoryItemId) === inventoryItemId
    );
    const uid = existing?.uid ?? crypto.randomUUID();
    const next: Details = {
      ...details.value,
      [uid]: existing
        ? {
            ...existing,
            quantity: String((Number(existing.quantity) || 0) + 1),
          }
        : {
            id: null,
            uid,
            inventoryItemId,
            supplierSku: '',
            quantity: '1',
            unitCost: '0',
          },
    };

    selectedItemId.value = '';
    emit('update:value', next, 'discrete');
  }
</script>

<template>
  <div class="purchase-order-details">
    <table class="data fullwidth">
      <thead>
        <tr>
          <th>{{ control.props.labels.item }}</th>
          <th class="purchase-order-details__sku">
            {{ control.props.labels.supplierSku }}
          </th>
          <th class="purchase-order-details__number">
            {{ control.props.labels.quantity }}
          </th>
          <th class="purchase-order-details__number">
            {{ control.props.labels.unitCost }} ({{ control.props.currency }})
          </th>
          <th class="rightalign">
            {{ control.props.labels.lineTotal }}
          </th>
          <th v-if="editable" class="thin"></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.uid">
          <td>
            <span v-if="itemHtml(row)" v-html="itemHtml(row)"></span>
            <span v-else>{{ itemLabel(row) }}</span>
          </td>
          <td>
            <craft-input
              :label="`${control.props.labels.supplierSku} ${itemLabel(row)}`"
              label-sr-only
              :readonly="!editable"
              .value="row.supplierSku ?? ''"
              @input="set(row.uid, 'supplierSku', $event)"
            />
          </td>
          <td>
            <craft-input
              type="number"
              min="1"
              step="1"
              :label="`${control.props.labels.quantity} ${itemLabel(row)}`"
              label-sr-only
              :readonly="!editable"
              .value="String(row.quantity)"
              @input="set(row.uid, 'quantity', $event)"
            />
          </td>
          <td>
            <craft-input
              type="number"
              min="0"
              step="any"
              inputmode="decimal"
              :label="`${control.props.labels.unitCost} ${itemLabel(row)}`"
              label-sr-only
              :readonly="!editable"
              .value="String(row.unitCost)"
              @input="set(row.uid, 'unitCost', $event)"
            />
          </td>
          <td class="rightalign">
            {{ money.format(lineTotal(row)) }}
          </td>
          <td v-if="editable" class="thin">
            <craft-button
              type="button"
              size="small"
              appearance="plain"
              icon="xmark"
              :aria-label="control.props.labels.remove"
              :title="control.props.labels.remove"
              @click="remove(row.uid)"
            />
          </td>
        </tr>
        <tr>
          <td colspan="4" class="rightalign">
            <strong>{{ control.props.labels.subtotal }}</strong>
          </td>
          <td class="rightalign">
            <strong>{{ money.format(subtotal) }}</strong>
          </td>
          <td v-if="editable"></td>
        </tr>
      </tbody>
    </table>

    <div v-if="editable" class="purchase-order-details__add">
      <craft-combobox
        class="purchase-order-details__picker"
        :placeholder="control.props.labels.select"
        :label="control.props.labels.select"
        label-sr-only
        show-all-on-empty
        require-option-match
        .options="control.props.options"
        .value="selectedItemId"
        @change="onItemSelected"
      />
      <craft-button
        type="button"
        variant="secondary"
        :disabled="!selectedItemId"
        @click="add"
      >
        {{ control.props.labels.add }}
      </craft-button>
    </div>
  </div>
</template>

<style scoped>
  .purchase-order-details__sku {
    width: 18%;
  }

  .purchase-order-details__number {
    width: 14%;
  }

  .purchase-order-details__add {
    display: flex;
    gap: 0.5rem;
    align-items: center;
    margin-top: 0.75rem;
  }

  .purchase-order-details__picker {
    flex-grow: 1;
  }
</style>
