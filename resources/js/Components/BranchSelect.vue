<script setup>
import { computed, nextTick, ref } from 'vue';

const props = defineProps({
    // Внешняя метка «Branch» связывается с полем через этот id.
    id: {
        type: String,
        default: null,
    },
    branches: {
        type: Array,
        default: () => [],
    },
    modelValue: {
        type: String,
        default: '',
    },
    disabled: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['update:modelValue']);

const UNITS = [
    ['year', 31536000],
    ['month', 2592000],
    ['week', 604800],
    ['day', 86400],
    ['hour', 3600],
    ['minute', 60],
];

// «3 days ago» рядом с веткой: без этого сортировка по свежести читается как случайная.
const relativeTime = (iso) => {
    const seconds = (Date.now() - new Date(iso).getTime()) / 1000;

    if (Number.isNaN(seconds)) return null;
    if (seconds < 60) return 'just now';

    // Локаль задаём явно: интерфейс англоязычный, локаль браузера тут не при чём.
    const formatter = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

    for (const [unit, size] of UNITS) {
        if (seconds >= size) {
            return formatter.format(-Math.floor(seconds / size), unit);
        }
    }

    return null;
};

const branchLabel = (branch) => {
    const when = branch.committed_at ? relativeTime(branch.committed_at) : null;

    return when ? `${branch.name} · ${when}` : branch.name;
};

const listboxId = computed(() => (props.id ? `${props.id}-listbox` : null));

// query !== null — в поле идёт поиск; иначе в поле показана выбранная ветка.
const query = ref(null);
const open = ref(false);
const highlighted = ref(0);
const listbox = ref(null);

const filtered = computed(() => {
    const search = query.value?.trim().toLowerCase();

    if (!search) return props.branches;

    return props.branches.filter((branch) =>
        branch.name.toLowerCase().includes(search),
    );
});

const inputValue = computed(() => query.value ?? props.modelValue);

const focusInput = (event) => {
    if (props.disabled) return;

    // Текст выбран целиком: первый же набранный символ ищет, но контекст не теряется.
    query.value = props.modelValue;
    event.target.select();

    highlighted.value = filtered.value.findIndex(
        (branch) => branch.name === props.modelValue,
    );
    if (highlighted.value < 0) highlighted.value = 0;
    open.value = true;
};

const onInput = (event) => {
    query.value = event.target.value;
    highlighted.value = 0;
    open.value = true;
};

const scrollToHighlighted = async () => {
    await nextTick();
    const node = listbox.value?.querySelector(
        `[data-index="${highlighted.value}"]`,
    );
    node?.scrollIntoView({ block: 'nearest' });
};

const moveHighlight = (offset) => {
    const count = filtered.value.length;

    if (!count) return;

    highlighted.value = (highlighted.value + offset + count) % count;
    scrollToHighlighted();
};

const select = (branch) => {
    emit('update:modelValue', branch.name);
    query.value = null;
    open.value = false;
};

// Закрытие без выбора ничего не меняет: поле снова показывает выбранную ветку,
// недопечатанный поиск не превращается в ветку сам собой.
const close = () => {
    open.value = false;
    query.value = null;
};

const onFocusOut = (event) => {
    if (event.currentTarget.contains(event.relatedTarget)) return;

    close();
};

// Повторный клик в уже сфокусированное поле не даёт focus-события — открываем список сами.
const onFieldClick = (event) => {
    if (!open.value) focusInput(event);
};

const onKeydown = (event) => {
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        moveHighlight(1);
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        moveHighlight(-1);
    } else if (event.key === 'Enter') {
        if (!open.value) return;

        event.preventDefault();
        const branch = filtered.value[highlighted.value];
        if (branch) select(branch);
    } else if (event.key === 'Escape') {
        if (!open.value) return;

        event.preventDefault();
        close();
    }
};
</script>

<template>
    <div class="relative flex-1 min-w-0" @focusout="onFocusOut">
        <input
            :id="id"
            type="text"
            autocomplete="off"
            role="combobox"
            :aria-expanded="open"
            aria-haspopup="listbox"
            :aria-controls="listboxId"
            :aria-activedescendant="open && listboxId ? `${listboxId}-option-${highlighted}` : null"
            :value="inputValue"
            :disabled="disabled"
            :placeholder="modelValue || 'Select branch'"
            class="block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-300"
            @focus="focusInput"
            @click="onFieldClick"
            @input="onInput"
            @keydown="onKeydown"
        />
        <ul
            v-if="open"
            :id="listboxId"
            ref="listbox"
            role="listbox"
            class="absolute z-10 mt-1 max-h-72 w-full overflow-auto rounded-md border border-gray-300 bg-white py-1 text-sm shadow-lg dark:border-gray-600 dark:bg-gray-900"
        >
            <li
                v-if="filtered.length === 0"
                class="px-3 py-1.5 text-gray-400 dark:text-gray-500"
            >
                No branches match
            </li>
            <li
                v-for="(branch, index) in filtered"
                :id="`${listboxId}-option-${index}`"
                :key="branch.name"
                :data-index="index"
                role="option"
                :aria-selected="branch.name === modelValue"
                class="cursor-pointer px-3 py-1.5"
                :class="
                    index === highlighted
                        ? 'bg-indigo-50 text-indigo-900 dark:bg-gray-700 dark:text-gray-100'
                        : 'text-gray-700 dark:text-gray-300'
                "
                @mousemove="highlighted = index"
                @mousedown.prevent
                @click="select(branch)"
            >
                {{ branchLabel(branch) }}
            </li>
        </ul>
    </div>
</template>
