<script setup>
    import {t} from '../../i18n.js';
    import {computed, onBeforeUnmount, onMounted, ref, watch} from 'vue';
    import {loadModule, paymentContext, ui} from '../../gateway.js';
    import {state} from '../../store.js';

    /**
     * Mounts a gateway’s checkout module. The checkout owns the Pay button and calls `submit()` through this component.
     */
    const props = defineProps({
        gateway: {type: Object, required: true},
        amount: {type: Object, required: true},
        paymentAmount: {type: String, default: null},
    });
    const emit = defineEmits(['ready', 'reset', 'error']);

    const element = ref(null);
    let handle = null;

    const context = () =>
        paymentContext(props.gateway, {
            amount: props.amount,
            paymentAmount: props.paymentAmount,
        });

    async function mount() {
        try {
            const module = await loadModule(props.gateway.moduleUrl);
            handle = await module.mount(element.value, context());
            emit('ready', {submitLabel: handle?.submitLabel ?? null});
        } catch (e) {
            element.value?.replaceChildren(
                ui.alert(
                    e.message || t('This payment method couldn’t be loaded.')
                )
            );
            emit('error', e.message);
        }
    }

    onMounted(mount);
    onBeforeUnmount(() => handle?.destroy?.());

    // Modules that keep their UI in step with the cart’s addresses get `addressChanged()`; others are mounted again
    const addresses = computed(() =>
        JSON.stringify([
            state.cart?.shippingAddress,
            state.cart?.billingAddress,
        ])
    );
    watch(addresses, async () => {
        if (!handle) return;
        if (handle.addressChanged) {
            handle.addressChanged(context());
            return;
        }
        handle.destroy?.();
        handle = null;
        element.value?.replaceChildren();
        emit('reset');
        await mount();
    });

    /** Takes the payment. Resolves to a `startPayment`/`completePayment` payload. */
    async function submit() {
        if (!handle) return {status: 'FAILED', message: null};
        return handle.submit();
    }

    defineExpose({submit});
</script>

<template>
    <div ref="element" />
</template>
