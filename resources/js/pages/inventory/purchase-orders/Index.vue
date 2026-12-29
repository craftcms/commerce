<script setup lang="ts">
  import {
    appendIndexQuery,
    CpButtonLink,
    ElementIndexPage,
    useAppLayout,
    useCustomizeSources,
    type ElementIndexRoute,
    type NavItem,
  } from '@craftcms/cp';

  const props = defineProps<{
    indexUrl: string;
    newPurchaseOrderUrl: string | null;
    newPurchaseOrderLabel: string;
    suppliersUrl: string | null;
    suppliersLabel: string;
    sourceNavItems?: NavItem[];
    elementType?: string | null;
    page?: string | null;
    source?: {key?: string | null} | null;
  }>();

  // `indexUrl` carries the `site` param `Url::cpUrl()` adds, which the index
  // query is merged over.
  const route: ElementIndexRoute = {
    url: (query = {}) => {
      const [path = '', search = ''] = props.indexUrl.split('?');

      return appendIndexQuery(path, {
        ...Object.fromEntries(new URLSearchParams(search)),
        ...query,
      });
    },
  };

  const subnavActions = useCustomizeSources(() => ({
    elementType: props.elementType,
    page: props.page,
    sourceKey: props.source?.key,
    route,
  }));

  useAppLayout(() => ({
    subnav: props.sourceNavItems ?? [],
    subnavActions: subnavActions.value,
  }));
</script>

<template>
  <ElementIndexPage :route="route">
    <template #toolbar-actions>
      <CpButtonLink
        v-if="suppliersUrl"
        :href="suppliersUrl"
        :inertia="false"
        variant="secondary"
        icon="building"
        >{{ suppliersLabel }}</CpButtonLink
      >
      <!-- A full page load: the create action redirects to the edit screen. -->
      <CpButtonLink
        v-if="newPurchaseOrderUrl"
        :href="newPurchaseOrderUrl"
        :inertia="false"
        icon="plus"
        >{{ newPurchaseOrderLabel }}</CpButtonLink
      >
    </template>
  </ElementIndexPage>
</template>
