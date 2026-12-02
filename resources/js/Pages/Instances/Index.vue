<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DeployStatusBadge from '@/Components/DeployStatusBadge.vue';
import InstanceDatabaseName from '@/Components/InstanceDatabaseName.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, onMounted, reactive } from 'vue';

const props = defineProps({
    instances: {
        type: Array,
        required: true,
    },
    // id инстанса → имя БД из его .env. Приезжает отдельным запросом: см. Inertia::defer.
    databases: {
        type: Object,
        default: null,
    },
    // id инстанса → размеры логов, кэшей, загрузок и дампов. Тоже отложенный, своей группой.
    disk: {
        type: Object,
        default: null,
    },
    // Разделы, на которых лежат инстансы и дампы: свободно / всего. Та же отложенная группа.
    volumes: {
        type: Array,
        default: null,
    },
});

// Меньше десятой части раздела — пора чистить, пока деплой не упал посреди npm install.
const isLow = (volume) => volume.total > 0 && volume.free / volume.total < 0.1;

const usedPercent = (volume) =>
    volume.total > 0 ? Math.round(((volume.total - volume.free) / volume.total) * 100) : 0;

// Классы цвета пишутся целиком: Tailwind ищет их в исходнике как строки.
const diskAreas = [
    { key: 'logs', label: 'Logs', color: 'bg-amber-400' },
    { key: 'cache', label: 'Cache', color: 'bg-sky-400' },
    { key: 'uploads', label: 'Uploads', color: 'bg-emerald-500' },
    { key: 'backups', label: 'Backups', color: 'bg-violet-500' },
];

const formatSize = (bytes) => {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 ** 2) return `${Math.round(bytes / 1024)} KB`;
    if (bytes < 1024 ** 3) return `${(bytes / 1024 ** 2).toFixed(1)} MB`;
    return `${(bytes / 1024 ** 3).toFixed(2)} GB`;
};

const dependencyAreas = [
    { key: 'vendor', label: 'vendor', color: 'bg-rose-400' },
    { key: 'node_modules', label: 'node_modules', color: 'bg-lime-500' },
    { key: '.git', label: '.git', color: 'bg-slate-500' },
];

// id инстанса → { loading, error, data }. vendor, node_modules и .git считаются только по кнопке:
// обход занимает секунды, а нужен редко.
const dependencies = reactive({});

const loadDependencies = async (id) => {
    dependencies[id] = { loading: true, error: '', data: dependencies[id]?.data ?? null };

    try {
        const { data } = await axios.get(route('instances.disk.dependencies', id));
        dependencies[id].data = data;
    } catch (error) {
        dependencies[id].error = error.response?.data?.message ?? 'Failed to count dependencies.';
    } finally {
        dependencies[id].loading = false;
    }
};

const clearingLogs = reactive({});

const clearLogs = async (instance) => {
    if (!confirm(`Clear the logs of ${instance.name}? Files written within the last day are emptied, older ones are deleted.`)) return;

    clearingLogs[instance.id] = true;

    try {
        await axios.delete(route('instances.log.destroy', instance.id));
        router.reload({ only: ['disk', 'volumes'] });
    } catch (error) {
        alert(error.response?.data?.message ?? 'Failed to clear the logs.');
    } finally {
        clearingLogs[instance.id] = false;
    }
};

const page = usePage();

// id инстанса → идёт ли постановка gc в очередь и чем она кончилась отказом. Ошибки деплоя
// приходят общим ключом deploy, поэтому привязываем их к карточке, с которой нажали.
const gcPending = reactive({});
const gcErrors = reactive({});

const isBusy = (instance) => ['pending', 'running'].includes(instance.latest_deployment?.status);

// Префикс строки о деплое: занятый инстанс сразу говорит, чем именно он занят.
const deploymentPrefix = (deployment) =>
    deployment.status === 'pending' ? 'Queued' : deployment.status === 'running' ? 'Deploying' : 'Last';

const runGc = (instance) => {
    if (
        instance.hold &&
        instance.hold.user_id !== page.props.auth.user?.id &&
        !confirm(`${instance.hold.user} is testing on ${instance.name} until ${formatMoment(instance.hold.until)}. Run git gc anyway?`)
    ) {
        return;
    }

    gcErrors[instance.id] = '';

    router.post(
        route('instances.deploy', instance.id),
        { action: 'gc' },
        {
            preserveScroll: true,
            onStart: () => (gcPending[instance.id] = true),
            onFinish: () => (gcPending[instance.id] = false),
            onError: (errors) => (gcErrors[instance.id] = errors.deploy ?? Object.values(errors)[0]),
        },
    );
};

const sumAreas = (usage, areas) => areas.reduce((sum, { key }) => sum + (usage?.[key]?.bytes ?? 0), 0);

const instanceTotal = (id) =>
    sumAreas(props.disk?.[id], diskAreas) + sumAreas(dependencies[id]?.data, dependencyAreas);

const diskSegments = (id) => {
    const total = instanceTotal(id);

    if (total === 0) return [];

    return [
        ...diskAreas.map((area) => ({ ...area, usage: props.disk?.[id]?.[area.key] })),
        ...dependencyAreas.map((area) => ({ ...area, usage: dependencies[id]?.data?.[area.key] })),
    ]
        .filter(({ usage }) => usage?.bytes > 0)
        .map(({ usage, ...area }) => ({
            ...area,
            bytes: usage.bytes,
            percent: (usage.bytes / total) * 100,
        }));
};

const grandTotal = computed(() =>
    props.disk ? Object.keys(props.disk).reduce((sum, id) => sum + instanceTotal(id), 0) : null,
);

const formatMoment = (value) =>
    new Date(value).toLocaleString(undefined, {
        dateStyle: 'short',
        timeStyle: 'short',
    });

onMounted(() => {
    router.reload({ only: ['databases'] });
});
</script>

<template>
    <Head title="Instances" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-baseline justify-between gap-4">
                <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-200">
                    Instances
                </h2>
                <div class="flex flex-wrap items-baseline justify-end gap-x-4 gap-y-1 text-sm">
                    <span
                        v-if="grandTotal !== null && instances.length > 0"
                        class="text-gray-500 dark:text-gray-400"
                        title="Logs, caches, uploads and DB dumps of all listed instances; vendor, node_modules and .git only where counted"
                    >
                        Disk: {{ formatSize(grandTotal) }}
                    </span>
                    <span
                        v-for="volume in volumes ?? []"
                        :key="volume.path"
                        class="inline-flex flex-col gap-1"
                        :class="
                            isLow(volume)
                                ? 'font-medium text-red-600 dark:text-red-400'
                                : 'text-gray-500 dark:text-gray-400'
                        "
                        :title="`Partition of ${volume.path}: ${usedPercent(volume)}% used`"
                    >
                        <span>Free: {{ formatSize(volume.free) }} of {{ formatSize(volume.total) }}</span>
                        <span
                            class="block h-1.5 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700"
                            role="progressbar"
                            :aria-valuenow="usedPercent(volume)"
                            aria-valuemin="0"
                            aria-valuemax="100"
                            :aria-label="`Used space on ${volume.path}`"
                        >
                            <span
                                class="block h-full rounded-full"
                                :class="isLow(volume) ? 'bg-red-500 dark:bg-red-400' : 'bg-indigo-500 dark:bg-indigo-400'"
                                :style="{ width: `${usedPercent(volume)}%` }"
                            />
                        </span>
                    </span>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div
                    v-if="instances.length === 0"
                    class="rounded-lg bg-white p-6 text-gray-500 shadow-sm dark:bg-gray-800 dark:text-gray-400"
                >
                    No instances available.
                </div>

                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div
                        v-for="instance in instances"
                        :key="instance.id"
                        class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm transition hover:border-gray-300 hover:shadow dark:border-gray-700 dark:bg-gray-800 dark:hover:border-gray-600"
                    >
                        <div class="mb-2 flex items-start justify-between gap-2">
                            <Link
                                :href="route('instances.show', instance.id)"
                                class="font-medium text-gray-900 hover:text-indigo-700 dark:text-gray-100 dark:hover:text-indigo-400"
                            >
                                {{ instance.name }}
                            </Link>
                            <DeployStatusBadge
                                v-if="instance.latest_deployment"
                                :status="instance.latest_deployment.status"
                            />
                        </div>
                        <p class="truncate text-sm text-gray-500 dark:text-gray-400">
                            {{ instance.path }}
                        </p>
                        <p
                            v-if="instance.hold"
                            class="mt-2 truncate rounded bg-amber-50 px-2 py-1 text-xs text-amber-900 dark:bg-amber-900/30 dark:text-amber-200"
                        >
                            Taken by {{ instance.hold.user }} until
                            {{ formatMoment(instance.hold.until) }}
                            <span v-if="instance.hold.note">— {{ instance.hold.note }}</span>
                        </p>
                        <div class="mt-3 space-y-1 text-xs text-gray-400 dark:text-gray-500">
                            <p
                                v-if="instance.latest_deployment"
                                :class="isBusy(instance) ? 'text-amber-600 dark:text-amber-400' : ''"
                            >
                                {{ deploymentPrefix(instance.latest_deployment) }}:
                                {{ instance.latest_deployment.action }}
                                <span v-if="instance.latest_deployment.branch">
                                    ({{ instance.latest_deployment.branch }})
                                </span>
                                <span v-if="instance.latest_deployment.user">
                                    by {{ instance.latest_deployment.user }}
                                </span>
                            </p>
                            <p class="truncate">
                                DB:
                                <span v-if="!databases" class="text-gray-300 dark:text-gray-600">…</span>
                                <InstanceDatabaseName
                                    v-else
                                    :name="databases[instance.id]"
                                    :instance="instance.name"
                                    empty-text="unknown"
                                />
                            </p>
                        </div>
                        <div class="mt-3 border-t border-gray-100 pt-3 text-xs dark:border-gray-700">
                            <p v-if="!disk" class="text-gray-300 dark:text-gray-600">Disk usage…</p>
                            <p v-else-if="!disk[instance.id]" class="text-gray-400 dark:text-gray-500">
                                Disk usage unknown: instance path is not readable.
                            </p>
                            <div
                                v-if="disk && disk[instance.id] && diskSegments(instance.id).length"
                                class="mb-2 flex h-2 gap-px overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"
                                role="img"
                                :aria-label="diskSegments(instance.id).map((s) => `${s.label} ${formatSize(s.bytes)}`).join(', ')"
                            >
                                <span
                                    v-for="segment in diskSegments(instance.id)"
                                    :key="segment.key"
                                    class="block h-full min-w-[2px]"
                                    :class="segment.color"
                                    :style="{ width: `${segment.percent}%` }"
                                    :title="`${segment.label}: ${formatSize(segment.bytes)} (${Math.round(segment.percent)}%)`"
                                />
                            </div>
                            <dl v-if="disk && disk[instance.id]" class="grid grid-cols-2 gap-x-4 gap-y-1">
                                <div
                                    v-for="area in diskAreas"
                                    :key="area.key"
                                    class="flex justify-between gap-2"
                                >
                                    <dt class="flex items-center gap-1.5 text-gray-400 dark:text-gray-500">
                                        <span class="size-2 shrink-0 rounded-full" :class="area.color" />{{ area.label }}
                                    </dt>
                                    <dd
                                        v-if="disk[instance.id][area.key]"
                                        class="text-gray-700 dark:text-gray-300"
                                        :title="`${disk[instance.id][area.key].files} files${disk[instance.id][area.key].partial ? ', counting stopped early' : ''}`"
                                    >
                                        <span v-if="disk[instance.id][area.key].partial">≥ </span>{{ formatSize(disk[instance.id][area.key].bytes) }}
                                        <button
                                            v-if="area.key === 'logs' && instance.can_deploy && disk[instance.id].logs.bytes > 0"
                                            type="button"
                                            class="ml-1 font-medium text-red-600 hover:text-red-800 disabled:cursor-wait disabled:opacity-50 dark:text-red-400 dark:hover:text-red-300"
                                            :disabled="clearingLogs[instance.id]"
                                            title="Empty logs written within the last day, delete older ones"
                                            @click="clearLogs(instance)"
                                        >
                                            clear
                                        </button>
                                        <span
                                            v-if="area.key === 'backups'"
                                            class="text-gray-400 dark:text-gray-500"
                                        >({{ disk[instance.id][area.key].files }})</span>
                                    </dd>
                                    <dd v-else class="text-gray-300 dark:text-gray-600">—</dd>
                                </div>
                                <template v-if="dependencies[instance.id]?.data">
                                    <div
                                        v-for="area in dependencyAreas"
                                        :key="area.key"
                                        class="flex justify-between gap-2"
                                    >
                                        <dt class="flex min-w-0 items-center gap-1.5 text-gray-400 dark:text-gray-500">
                                            <span class="size-2 shrink-0 rounded-full" :class="area.color" /><span class="truncate">{{ area.label }}</span>
                                        </dt>
                                        <dd
                                            v-if="dependencies[instance.id].data[area.key]"
                                            class="whitespace-nowrap text-gray-700 dark:text-gray-300"
                                            :title="`${dependencies[instance.id].data[area.key].files} files${dependencies[instance.id].data[area.key].partial ? ', counting stopped early' : ''}`"
                                        >
                                            <span v-if="dependencies[instance.id].data[area.key].partial">≥ </span>{{ formatSize(dependencies[instance.id].data[area.key].bytes) }}
                                        </dd>
                                        <dd v-else class="text-gray-300 dark:text-gray-600">—</dd>
                                    </div>
                                </template>
                                <div class="col-span-2 flex justify-between gap-2 font-medium">
                                    <dt class="text-gray-500 dark:text-gray-400">Total</dt>
                                    <dd class="text-gray-900 dark:text-gray-100">
                                        {{ formatSize(instanceTotal(instance.id)) }}
                                    </dd>
                                </div>
                            </dl>
                            <div v-if="disk && disk[instance.id]" class="mt-2 flex flex-wrap gap-x-3 gap-y-1">
                                <button
                                    type="button"
                                    class="text-xs font-medium text-indigo-600 hover:text-indigo-800 disabled:cursor-wait disabled:opacity-50 dark:text-indigo-400 dark:hover:text-indigo-300"
                                    :disabled="dependencies[instance.id]?.loading"
                                    @click="loadDependencies(instance.id)"
                                >
                                    <template v-if="dependencies[instance.id]?.loading">Counting vendor, node_modules and .git…</template>
                                    <template v-else-if="dependencies[instance.id]?.data">Recount vendor, node_modules and .git</template>
                                    <template v-else>Count vendor, node_modules and .git</template>
                                </button>
                                <button
                                    v-if="instance.can_deploy"
                                    type="button"
                                    class="text-xs font-medium text-indigo-600 hover:text-indigo-800 disabled:cursor-not-allowed disabled:opacity-50 dark:text-indigo-400 dark:hover:text-indigo-300"
                                    :disabled="gcPending[instance.id] || isBusy(instance)"
                                    :title="isBusy(instance) ? 'A deployment is in progress on this instance' : 'Pack .git of this stand (runs through the queue, log on the instance page)'"
                                    @click="runGc(instance)"
                                >
                                    Git gc
                                </button>
                                <p
                                    v-if="dependencies[instance.id]?.error"
                                    class="w-full text-red-600 dark:text-red-400"
                                >
                                    {{ dependencies[instance.id].error }}
                                </p>
                                <p v-if="gcErrors[instance.id]" class="w-full text-red-600 dark:text-red-400">
                                    {{ gcErrors[instance.id] }}
                                </p>
                            </div>
                        </div>
                        <div class="mt-3 space-y-1">
                            <a
                                v-if="instance.url"
                                :href="instance.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="block truncate text-xs font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300"
                            >
                                {{ instance.url }} ↗
                            </a>
                            <a
                                v-if="instance.tunnel_url"
                                :href="instance.tunnel_url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="block truncate text-xs font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300"
                            >
                                {{ instance.tunnel_url }} ↗ <span class="text-gray-400 dark:text-gray-500">(tunnel)</span>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
