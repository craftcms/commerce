<script setup>
    import {t} from '../../i18n.js';
    import {onBeforeUnmount, onMounted, ref} from 'vue';
    import {loadModule, paymentContext, ui} from '../../gateway.js';

    /**
     * Mounts a gateway’s checkout module. The checkout owns the Pay button and calls `submit()` through this component.
     */
    const props = defineProps({
        gateway: {type: Object, required: true},
        amount: {type: Object, required: true},
        paymentAmount: {type: String, default: null},
    });
    const emit = defineEmits(['ready', 'error']);

    const element = ref(null);
    let handle = null;

    onMounted(async () => {
        try {
            const module = await loadModule(props.gateway.moduleUrl);
            handle = await module.mount(
                element.value,
                paymentContext(props.gateway, {
                    amount: props.amount,
                    paymentAmount: props.paymentAmount,
                })
            );
            emit('ready', {submitLabel: handle?.submitLabel ?? null});
        } catch (e) {
            element.value?.replaceChildren(
                ui.alert(
                    e.message || t('This payment method couldn’t be loaded.')
                )
            );
            emit('error', e.message);
        }
    });

    onBeforeUnmount(() => handle?.destroy?.());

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
