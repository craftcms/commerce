<script setup lang="ts">
  import {createElementSelectorModal} from '@craftcms/cp';
  import type {
    SelectedElement,
    UiChangeKind,
    UiControlPayload,
  } from '@craftcms/cp';
  import {computed} from 'vue';

  type Detail = {
    id: number | string | null;
    uid: string;
    inventoryItemId: number | string | null;
    /** Set on lines added here, until the server resolves them to an inventory item. */
    variantId?: number;
    /** The picked variant's title, shown until the server renders the line's chip. */
    label?: string;
    supplierSku: string | null;
    quantity: number | string;
    unitCost: number | string;
  };

  type Details = Record<string, Detail>;

  type PurchaseOrderDetailsProps = {
    itemsHtml: Record<string, string>;
    itemLabels: Record<string, string>;
    listedVariantIds: number[];
    /** What each variant was last ordered at from this supplier. */
    lastOrderedTerms: {
      variantId: number;
      supplierSku: string | null;
      unitCost: number;
    }[];
    variantType: string;
    currency: string;
    labels: {
      item: string;
      supplierSku: string;
      quantity: string;
      unitCost: string;
      lineTotal: string;
      subtotal: string;
      add: string;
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
    return props.control.props.itemsHtml[row.uid] ?? null;
  }

  function itemLabel(row: Detail): string {
    return (
      props.control.props.itemLabels[row.uid] ??
      row.label ??
      String(row.inventoryItemId ?? row.variantId)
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

  /** Picks variants in the element selector modal, which searches and pages through them on the server. */
  function openSelector(): void {
    const pickedVariantIds = rows.value
      .map((row) => row.variantId)
      .filter((id): id is number => id !== undefined);

    createElementSelectorModal(props.control.props.variantType, {
      multiSelect: true,
      disabledElementIds: [
        ...props.control.props.listedVariantIds,
        ...pickedVariantIds,
      ],
      onSelect: add,
    });
  }

  function add(elements: SelectedElement[]): void {
    const next: Details = {...details.value};

    for (const element of elements) {
      const uid = crypto.randomUUID();
      const last = props.control.props.lastOrderedTerms.find(
        (terms) => terms.variantId === element.id
      );
      next[uid] = {
        id: null,
        uid,
        inventoryItemId: null,
        variantId: element.id,
        label: element.label,
        supplierSku: last?.supplierSku ?? '',
        quantity: '1',
        unitCost: last ? String(last.unitCost) : '0',
      };
    }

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
          <th class="rightalign purchase-order-details__total">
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
        <tr class="purchase-order-details__subtotal">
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

    <craft-button
      v-if="editable"
      class="purchase-order-details__add"
      type="button"
      variant="dashed"
      icon="plus"
      @click="openSelector"
    >
      {{ control.props.labels.add }}
    </craft-button>
  </div>
</template>

<style scoped>
  /* The CP only applies legacy table.data styles on legacy screens */
  table {
    width: 100%;
    border-collapse: collapse;
  }

  th,
  td {
    padding: var(--c-spacing-xs) var(--c-spacing-sm);
    text-align: start;
    vertical-align: middle;
  }

  th:first-child,
  td:first-child {
    padding-inline-start: 0;
  }

  thead th {
    font-weight: 600;
    white-space: nowrap;
    border-block-end: 1px solid var(--c-color-neutral-border-quiet);
  }

  .rightalign {
    text-align: end;
    white-space: nowrap;
  }

  .purchase-order-details__subtotal td {
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
  }

  .purchase-order-details__sku {
    width: 20%;
  }

  .purchase-order-details__number {
    width: 14%;
  }

  .purchase-order-details__total {
    width: 12%;
  }

  .purchase-order-details__add {
    margin-top: 0.75rem;
  }
</style>
