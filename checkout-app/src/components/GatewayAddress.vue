<script setup>
    import {t} from '../i18n.js';
    import {onBeforeUnmount, onMounted, ref} from 'vue';
    import {addressContext, loadModule, ui} from '../gateway.js';

    /**
     * Collects an address with a gateway’s own UI (see `CheckoutAddressGatewayInterface`), in place of the checkout’s
     * fields. The gateway reports each complete address, which the checkout saves like one typed into its own fields.
     */
    const props = defineProps({
        gateway: {type: Object, required: true},
        type: {type: String, required: true},
        address: {type: Object, default: null},
        errors: {type: Array, default: () => []},
    });
    const emit = defineEmits(['change']);

    const element = ref(null);
    let handle = null;

    onMounted(async () => {
        try {
            const module = await loadModule(props.gateway.moduleUrl);
            handle = await module.mountAddress(
                element.value,
                addressContext(props.gateway, {
                    type: props.type,
                    address: props.address,
                    onChange: (address) => emit('change', address),
                })
            );
        } catch (e) {
            element.value?.replaceChildren(
                ui.alert(e.message || t('The address form couldn’t be loaded.'))
            );
        }
    });

    onBeforeUnmount(() => handle?.destroy?.());
</script>

<template>
    <div>
        <div ref="element" />
        <p v-for="e in errors" :key="e" class="mt-2 text-sm text-red-600">
            {{ e }}
        </p>
    </div>
</template>
