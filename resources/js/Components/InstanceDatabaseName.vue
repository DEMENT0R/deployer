<script setup>
import { computed } from 'vue';

const props = defineProps({
    name: {
        type: String,
        default: null,
    },
    instance: {
        type: String,
        required: true,
    },
    // Что показать, если БД в .env нет: в карточках «unknown», в таблице админки «—».
    emptyText: {
        type: String,
        default: '—',
    },
});

// Имя БД должно быть узнаваемым: содержать имя инстанса или слово instance.
// Регистр и разделители не важны, чтобы «kvn lk 2» совпадало с «kvn_lk_2».
const normalize = (value) => value.toLowerCase().replace(/[^\p{L}\p{N}]/gu, '');

const misnamed = computed(() => {
    if (!props.name) return false;

    const database = normalize(props.name);

    return !database.includes(normalize(props.instance)) && !database.includes('instance');
});
</script>

<template>
    <span
        v-if="misnamed"
        class="rounded bg-amber-100 px-1.5 py-0.5 font-medium text-amber-900 dark:bg-amber-900/40 dark:text-amber-200"
        :title="`The database name does not mention the instance name or “instance”. Check that it points to ${instance}'s database.`"
    >{{ name }}</span>
    <span v-else-if="name">{{ name }}</span>
    <span v-else class="text-gray-400 dark:text-gray-500">{{ emptyText }}</span>
</template>
