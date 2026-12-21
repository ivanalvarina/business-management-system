<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';

export type PickerProduct = {
    id: number;
    code: string;
    name: string;
};

const props = defineProps<{
    products: PickerProduct[];
    description: string;
    compact?: boolean;
}>();

const productId = defineModel<number | null>({ required: true });

const emit = defineEmits<{
    'update:description': [value: string];
    /** Fired after a product or a manual item is picked, like a select's change event. */
    change: [];
}>();

const MAX_RESULTS = 20;

const input = ref<HTMLInputElement | null>(null);
const open = ref(false);
const query = ref('');
const highlighted = ref(0);
const position = ref({ top: 0, left: 0, width: 0 });

const selected = computed(() =>
    props.products.find((product) => product.id === productId.value),
);

const displayValue = computed(() => {
    if (selected.value) {
        return `${selected.value.code} - ${selected.value.name}`;
    }

    return props.description.trim() === '' ? '' : 'Manual item';
});

const matches = computed(() => {
    const term = query.value.trim().toLowerCase();

    return props.products
        .filter(
            (product) =>
                term === '' ||
                product.code.toLowerCase().includes(term) ||
                product.name.toLowerCase().includes(term),
        )
        .slice(0, MAX_RESULTS);
});

/** Products first, then the "use as manual item" choice. */
const optionCount = computed(() => matches.value.length + 1);

const placeDropdown = () => {
    const rect = input.value?.getBoundingClientRect();

    if (rect) {
        position.value = {
            top: rect.bottom + 4,
            left: rect.left,
            width: Math.max(rect.width, 288),
        };
    }
};

const openList = () => {
    query.value = '';
    highlighted.value = 0;
    placeDropdown();
    open.value = true;
    window.addEventListener('scroll', placeDropdown, true);
    window.addEventListener('resize', placeDropdown);
};

const closeList = () => {
    open.value = false;
    window.removeEventListener('scroll', placeDropdown, true);
    window.removeEventListener('resize', placeDropdown);
};

onBeforeUnmount(closeList);

const chooseProduct = (product: PickerProduct) => {
    productId.value = product.id;
    emit('change');
    closeList();
    input.value?.blur();
};

const chooseManual = () => {
    productId.value = null;

    if (query.value.trim() !== '') {
        emit('update:description', query.value.trim());
    }

    emit('change');
    closeList();
    input.value?.blur();
};

const onInput = (event: Event) => {
    query.value = (event.target as HTMLInputElement).value;
    highlighted.value = 0;

    if (!open.value) {
        openList();
    }
};

const moveHighlight = async (offset: 1 | -1) => {
    if (!open.value) {
        openList();

        return;
    }

    highlighted.value =
        (highlighted.value + offset + optionCount.value) % optionCount.value;
    await nextTick();
    document
        .querySelector('[data-item-picker-active="true"]')
        ?.scrollIntoView({ block: 'nearest' });
};

const chooseHighlighted = () => {
    const product = matches.value[highlighted.value];

    if (product) {
        chooseProduct(product);
    } else {
        chooseManual();
    }
};
</script>

<template>
    <div>
        <input
            ref="input"
            type="text"
            autocomplete="off"
            :value="open ? query : displayValue"
            :placeholder="
                open ? 'Search code or name, or type a new item' : 'Search item'
            "
            :class="[
                'w-full rounded-md border border-input bg-background text-sm',
                compact ? 'h-8 px-2' : 'h-9 px-3',
                !open && !selected && displayValue
                    ? 'text-muted-foreground italic'
                    : '',
            ]"
            @focus="openList"
            @input="onInput"
            @blur="closeList"
            @keydown.down.prevent="moveHighlight(1)"
            @keydown.up.prevent="moveHighlight(-1)"
            @keydown.enter.prevent="chooseHighlighted"
            @keydown.esc.prevent="input?.blur()"
        />

        <Teleport to="body">
            <ul
                v-if="open"
                class="fixed z-50 max-h-72 overflow-y-auto rounded-md border bg-popover p-1 text-sm text-popover-foreground shadow-md"
                :style="{
                    top: `${position.top}px`,
                    left: `${position.left}px`,
                    width: `${position.width}px`,
                }"
            >
                <li
                    v-for="(product, productIndex) in matches"
                    :key="product.id"
                    :data-item-picker-active="productIndex === highlighted"
                    class="cursor-pointer rounded px-2 py-1.5"
                    :class="{ 'bg-accent': productIndex === highlighted }"
                    @mousedown.prevent="chooseProduct(product)"
                    @mouseenter="highlighted = productIndex"
                >
                    <span class="font-medium">{{ product.code }}</span>
                    <span class="text-muted-foreground">
                        - {{ product.name }}</span
                    >
                </li>
                <li
                    v-if="matches.length === 0 && query.trim() !== ''"
                    class="px-2 py-1.5 text-muted-foreground"
                >
                    No product matches.
                </li>
                <li
                    :data-item-picker-active="highlighted === matches.length"
                    class="mt-1 cursor-pointer rounded border-t px-2 py-1.5"
                    :class="{ 'bg-accent': highlighted === matches.length }"
                    @mousedown.prevent="chooseManual"
                    @mouseenter="highlighted = matches.length"
                >
                    <template v-if="query.trim() !== ''">
                        Use “<span class="font-medium">{{ query.trim() }}</span
                        >” as a manual item
                    </template>
                    <template v-else>
                        Manual item (type it in the description)
                    </template>
                </li>
            </ul>
        </Teleport>
    </div>
</template>
