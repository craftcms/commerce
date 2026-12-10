<script setup>
    import {onBeforeUnmount, onMounted, ref} from 'vue';
    import {expressContext, loadModule} from '../../gateway.js';

    /**
     * Express payment buttons, such as Apple Pay or Google Pay, from every gateway whose module has `mountExpress()`.
     * Shown above the checkout’s steps. Gateways that don’t offer any leave no trace.
     */
    const props = defineProps({gateways: {type: Array, required: true}});
    const emit = defineEmits(['result']);

    const slots = ref({});
    const shown = ref([]);
    const handles = [];

    onMounted(async () => {
        for (const gateway of props.gateways) {
            try {
                const module = await loadModule(gateway.moduleUrl);
                if (typeof module.mountExpress !== 'function') continue;
                shown.value.push(gateway.id);
                await new Promise((r) => requestAnimationFrame(r));
                const context = expressContext(gateway);
                context.onResult = (result) => emit('result', result);
                const handle = await module.mountExpress(
                    slots.value[gateway.id],
                    context
                );
                if (handle) handles.push(handle);
            } catch (e) {
                console.error(e);
            }
        }
    });

    onBeforeUnmount(() => handles.forEach((h) => h.destroy?.()));
</script>

<template>
    <div v-if="gateways.length" class="space-y-3 empty:hidden">
        <div
            v-for="g in gateways"
            v-show="shown.includes(g.id)"
            :key="g.id"
            :ref="(el) => (slots[g.id] = el)"
        />
    </div>
</template>
