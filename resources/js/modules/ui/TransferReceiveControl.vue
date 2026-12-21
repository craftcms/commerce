<script setup lang="ts">
  import type {UiChangeKind, UiControlPayload} from '@craftcms/cp';
  import {computed} from 'vue';

  type Quantities = {accept?: string; reject?: string};

  type Row = {
    uid: string;
    label: string;
    quantity: number;
    accepted: number;
    rejected: number;
    deletedMessage: string | null;
  };

  type TransferReceiveProps = {
    rows: Row[];
    showOutstanding?: boolean;
    labels: {
      outstanding: string;
      acceptAll: string;
      item: string;
      accepted: string;
      accept: string;
      rejected: string;
      reject: string;
    };
  };

  const props = defineProps<{
    control: UiControlPayload<TransferReceiveProps>;
    value: Record<string, Quantities> | Quantities[] | null;
    editable: boolean;
  }>();

  const emit = defineEmits<{
    (
      event: 'update:value',
      value: Record<string, Quantities>,
      kind: UiChangeKind
    ): void;
  }>();

  // An empty value arrives as `[]`, the PHP control's empty value.
  const quantities = computed<Record<string, Quantities>>(() =>
    Array.isArray(props.value) ? {} : {...(props.value ?? {})}
  );

  function outstanding(row: Row): number {
    return Math.max(0, row.quantity - row.accepted - row.rejected);
  }

  /** Fills every row's accept quantity with what's outstanding, less what's being rejected. */
  function acceptAll(): void {
    const next = {...quantities.value};

    for (const row of props.control.props.rows) {
      if (row.deletedMessage !== null) {
        continue;
      }

      const reject = Number(next[row.uid]?.reject) || 0;
      next[row.uid] = {
        ...next[row.uid],
        accept: String(Math.max(0, outstanding(row) - reject)),
      };
    }

    emit('update:value', next, 'discrete');
  }

  function quantity(uid: string, key: keyof Quantities): string {
    return quantities.value[uid]?.[key] ?? '';
  }

  function setQuantity(uid: string, key: keyof Quantities, event: Event): void {
    const value = (event.currentTarget as HTMLElement & {value: string}).value;

    emit(
      'update:value',
      {
        ...quantities.value,
        [uid]: {...quantities.value[uid], [key]: value},
      },
      'typing'
    );
  }
</script>

<template>
  <div>
    <table class="data fullwidth">
      <thead>
        <tr>
          <th>{{ control.props.labels.item }}</th>
          <th v-if="control.props.showOutstanding" class="rightalign">
            {{ control.props.labels.outstanding }}
          </th>
          <th v-if="!control.props.showOutstanding" class="rightalign">
            {{ control.props.labels.accepted }}
          </th>
          <th class="transfer-receive__input">
            {{ control.props.labels.accept }}
          </th>
          <th v-if="!control.props.showOutstanding" class="rightalign">
            {{ control.props.labels.rejected }}
          </th>
          <th class="transfer-receive__input">
            {{ control.props.labels.reject }}
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in control.props.rows" :key="row.uid">
          <td>{{ row.label }}</td>
          <td v-if="control.props.showOutstanding" class="rightalign">
            {{ outstanding(row) }}
          </td>
          <td v-if="!control.props.showOutstanding" class="rightalign">
            {{ row.accepted }}
          </td>
          <td>
            <craft-input
              type="number"
              min="0"
              :label="`${control.props.labels.accept} ${row.label}`"
              label-sr-only
              :placeholder="row.deletedMessage ?? ''"
              :disabled="!editable || row.deletedMessage !== null"
              .value="quantity(row.uid, 'accept')"
              @input="setQuantity(row.uid, 'accept', $event)"
            />
          </td>
          <td v-if="!control.props.showOutstanding" class="rightalign">
            {{ row.rejected }}
          </td>
          <td>
            <craft-input
              type="number"
              min="0"
              :label="`${control.props.labels.reject} ${row.label}`"
              label-sr-only
              :placeholder="row.deletedMessage ?? ''"
              :disabled="!editable || row.deletedMessage !== null"
              .value="quantity(row.uid, 'reject')"
              @input="setQuantity(row.uid, 'reject', $event)"
            />
          </td>
        </tr>
      </tbody>
    </table>
    <craft-button
      v-if="control.props.showOutstanding && editable"
      class="transfer-receive__accept-all"
      type="button"
      size="small"
      icon="check"
      @click="acceptAll"
    >
      {{ control.props.labels.acceptAll }}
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
  }

  /* The item takes whatever the quantity columns leave */
  th:first-child {
    width: 100%;
  }

  .transfer-receive__input {
    min-width: 6rem;
  }

  .rightalign {
    white-space: nowrap;
  }

  .transfer-receive__accept-all {
    margin-top: 0.75rem;
  }
</style>
