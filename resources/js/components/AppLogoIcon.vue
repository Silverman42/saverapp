<script setup lang="ts">
import { PiggyBank } from "@lucide/vue";
import { usePage } from "@inertiajs/vue3";
import { computed } from "vue";
import type { HTMLAttributes } from "vue";

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes["class"];
};

defineProps<Props>();

const page = usePage();
const logoUrl = computed(() => page.props.branding?.logoUrl ?? null);
</script>

<template>
    <img
        v-if="logoUrl"
        :src="logoUrl"
        :alt="`${page.props.name} logo`"
        :class="[className, $attrs.class, 'object-contain']"
    />
    <PiggyBank v-else :class="className" v-bind="$attrs" />
</template>
