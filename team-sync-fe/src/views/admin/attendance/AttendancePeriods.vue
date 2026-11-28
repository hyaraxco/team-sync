<template>
    <div class="attendance-periods-container p-3 sm:p-4 md:p-6 lg:p-8">
        <div class="max-w-7xl mx-auto space-y-6">
            <header class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4">
                <div>
                    <p class="text-brand-light text-sm">
                        Monitor period statuses, review timesheets, and access the payroll readiness workspace before
                        cutoff.
                    </p>
                </div>
                <div class="flex items-center gap-3">
                    <button
                        v-if="can('settings-hr-manage')"
                        type="button"
                        class="cursor-pointer rounded-lg border border-primary-700 bg-brand-primary px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-brand-primary/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                        @click="openCreateModal"
                    >
                        <Plus class="w-4 h-4 inline mr-1" />
                        Create Period
                    </button>
                    <button
                        type="button"
                        class="px-4 py-2 rounded-lg border border-brand-border text-brand-dark font-medium text-sm transition-colors cursor-pointer"
                        @click="fetchData"
                    >
                        Sync Latest
                    </button>
                </div>
            </header>

            <div class="grid gap-6 lg:grid-cols-3">
                <div
                    class="lg:col-span-2 space-y-4 rounded-2xl border border-brand-border bg-[var(--color-surface)] p-6 shadow-sm"
                >
                    <h2 class="text-lg font-bold text-brand-dark">Period History</h2>

                    <!-- Error State -->
                    <div
                        v-if="periodStore.error"
                        class="border border-red-200 rounded-2xl p-6 flex items-center gap-3 text-red-600"
                        style="background-color: var(--color-surface)"
                    >
                        <AlertTriangle class="w-5 h-5 shrink-0" />
                        <p>Failed to load attendance periods. Please try again later.</p>
                    </div>

                    <!-- Loading State -->
                    <div v-else-if="periodStore.loading" class="space-y-3">
                        <div
                            v-for="i in 4"
                            :key="i"
                            class="h-20 rounded-2xl motion-safe:animate-pulse"
                            style="background-color: var(--color-surface-muted)"
                        />
                    </div>

                    <!-- Empty State -->
                    <template v-else-if="!periods.length">
                        <EmptyState
                            icon="CalendarClock"
                            title="Data periode kosong"
                            subtitle="Buat periode kehadiran baru."
                        />
                    </template>

                    <!-- Period List -->
                    <div v-else class="space-y-3">
                        <button
                            v-for="period in periods"
                            :key="period.id"
                            type="button"
                            @click="selectPeriod(period)"
                            class="group flex items-center justify-between p-4 border rounded-2xl transition-all duration-200 cursor-pointer text-left w-full"
                            style="background-color: var(--color-surface)"
                            :class="
                                selectedPeriod?.id === period.id
                                    ? 'border-brand-primary shadow-md'
                                    : 'border-brand-border hover:ring-2 hover:ring-brand-primary/20'
                            "
                        >
                            <div class="flex items-center gap-4">
                                <div
                                    class="w-10 h-10 rounded-full flex items-center justify-center font-semibold text-sm"
                                    :class="{
                                        'bg-success-50 text-success-700': period.status === 'open',
                                        'bg-warning-50 text-warning-700': period.status === 'review',
                                        'bg-[var(--color-surface-muted)] text-brand-light': period.status === 'locked',
                                    }"
                                >
                                    {{ new Date(period.start_date).toLocaleString("default", { month: "short" }) }}
                                </div>
                                <div>
                                    <h3 class="font-semibold text-brand-dark">{{ period.month }}</h3>
                                    <p class="text-sm text-brand-light">
                                        {{ period.start_date }} — {{ period.end_date }}
                                    </p>
                                </div>
                            </div>

                            <div class="flex items-center gap-3">
                                <span
                                    class="px-2 py-1 text-xs font-semibold uppercase rounded-full border"
                                    :class="{
                                        'bg-success-50 border-success-200 text-success-700': period.status === 'open',
                                        'bg-warning-50 border-warning-200 text-warning-700': period.status === 'review',
                                        'bg-[var(--color-surface-muted)] border-brand-border text-brand-light':
                                            period.status === 'locked',
                                    }"
                                >
                                    {{ period.status }}
                                </span>
                                <ChevronRight
                                    class="w-4 h-4 text-brand-light group-hover:text-brand-dark transition-colors"
                                />
                            </div>
                        </button>
                    </div>
                </div>

                <!-- Readiness Sidebar -->
                <div class="lg:col-span-1">
                    <div
                        class="sticky top-8 rounded-2xl border border-brand-border p-6 shadow-sm"
                        style="background-color: var(--color-surface)"
                    >
                        <h2 class="text-lg font-bold text-brand-dark mb-4 flex items-center gap-2">
                            <CheckCircle class="w-5 h-5 text-green-500" />
                            Readiness Workspace
                        </h2>

                        <div v-if="!selectedPeriod" class="text-center py-12 px-4">
                            <Calendar class="w-12 h-12 mx-auto mb-3 text-brand-light opacity-60" />
                            <p class="text-brand-light text-sm">
                                Select an attendance period to view payroll readiness.
                            </p>
                        </div>

                        <div v-else class="space-y-4">
                            <div class="p-4 rounded-xl bg-[var(--color-surface-muted)] border border-brand-border">
                                <p class="text-sm text-brand-light mb-1">Selected Period</p>
                                <p class="text-lg font-semibold text-brand-dark">{{ selectedPeriod.month }}</p>
                            </div>

                            <div class="grid grid-cols-2 gap-3">
                                <div class="p-3 rounded-xl bg-success-50 border border-success-200">
                                    <p class="text-2xl font-bold text-success-700">{{ readinessCounts.ready }}</p>
                                    <p class="text-xs text-success-700 font-semibold">Ready</p>
                                </div>
                                <div class="p-3 rounded-xl bg-warning-50 border border-warning-200">
                                    <p class="text-2xl font-bold text-warning-700">{{ readinessCounts.warnings }}</p>
                                    <p class="text-xs text-warning-700 font-semibold">Warnings</p>
                                </div>
                                <div class="p-3 rounded-xl bg-danger-50 border border-danger-200 col-span-2">
                                    <p class="text-2xl font-bold text-danger-700">{{ readinessCounts.blocked }}</p>
                                    <p class="text-xs text-danger-700 font-semibold">Blocked</p>
                                </div>
                            </div>

                            <div class="pt-4 border-t border-brand-border space-y-3">
                                <button
                                    v-if="can('settings-hr-manage') && selectedPeriod.status === 'review'"
                                    type="button"
                                    @click="handleLockPeriod"
                                    :disabled="periodStore.loading"
                                    class="w-full py-3 rounded-lg font-semibold transition-all cursor-pointer bg-amber-500 text-white hover:bg-amber-600 disabled:opacity-50 disabled:cursor-not-allowed"
                                >
                                    Lock Period
                                </button>
                                <button
                                    v-if="can('payroll-create')"
                                    type="button"
                                    class="w-full py-3 rounded-lg font-semibold transition-all cursor-pointer"
                                    :class="
                                        selectedPeriod.status === 'review'
                                            ? 'border border-primary-700 bg-brand-primary text-white hover:brightness-110'
                                            : 'bg-[var(--color-surface-muted)] text-brand-light cursor-not-allowed'
                                    "
                                    :disabled="selectedPeriod.status !== 'review'"
                                    @click="handleGeneratePayroll"
                                >
                                    Generate Payroll
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Create Period Modal -->
        <ModalWrapper
            :show="isCreateModalOpen"
            title="Create Attendance Period"
            maxWidth="md"
            @close="closeCreateModal"
        >
            <form class="space-y-4" @submit.prevent="submitCreateForm">
                <div>
                    <label for="start-date" class="block text-sm font-medium text-brand-dark mb-2">Start Date</label>
                    <input
                        id="start-date"
                        v-model="createForm.start_date"
                        type="date"
                        required
                        class="w-full px-4 py-2 border border-brand-border rounded-lg focus:border-brand-primary focus:ring-1 focus:ring-brand-primary outline-none transition-colors"
                    />
                </div>

                <div>
                    <label for="end-date" class="block text-sm font-medium text-brand-dark mb-2">End Date</label>
                    <input
                        id="end-date"
                        v-model="createForm.end_date"
                        type="date"
                        required
                        class="w-full px-4 py-2 border border-brand-border rounded-lg focus:border-brand-primary focus:ring-1 focus:ring-brand-primary outline-none transition-colors"
                    />
                </div>

                <div>
                    <label for="cutoff-date" class="block text-sm font-medium text-brand-dark mb-2">Cutoff Date</label>
                    <input
                        id="cutoff-date"
                        v-model="createForm.cutoff_date"
                        type="date"
                        required
                        class="w-full px-4 py-2 border border-brand-border rounded-lg focus:border-brand-primary focus:ring-1 focus:ring-brand-primary outline-none transition-colors"
                    />
                </div>

                <div class="flex gap-3 pt-4">
                    <button
                        type="button"
                        :disabled="isSubmitting"
                        class="flex-1 px-4 py-2.5 rounded-lg border border-brand-border text-brand-dark font-medium text-sm hover:bg-[var(--color-surface-muted)] transition-colors cursor-pointer"
                        @click="closeCreateModal"
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        :disabled="isSubmitting"
                        class="flex-1 px-4 py-2.5 rounded-lg border border-primary-700 bg-brand-primary text-white font-medium text-sm hover:brightness-110 transition-all disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                    >
                        {{ isSubmitting ? "Creating..." : "Create Period" }}
                    </button>
                </div>
            </form>
        </ModalWrapper>

        <ConfirmationModal
            :show="showLockConfirm"
            :loading="periodStore.loading"
            title="Lock Attendance Period?"
            :message="`Locking '${selectedPeriod?.month}' will prevent any further attendance modifications. This action cannot be undone.`"
            confirm-text="Lock Period"
            cancel-text="Cancel"
            type="warning"
            @confirm="confirmLockPeriod"
            @cancel="showLockConfirm = false"
        />
    </div>
</template>

<script setup>
import { computed, ref, onMounted } from "vue";
import { useRouter } from "vue-router";
import { storeToRefs } from "pinia";
import { Plus, Calendar, CheckCircle, AlertTriangle, ChevronRight } from "lucide-vue-next";
import { useAttendancePeriodStore } from "@/stores/attendancePeriod";
import { useToast } from "@/composables/useToast";
import ModalWrapper from "@/components/common/ModalWrapper.vue";
import ConfirmationModal from "@/components/common/ConfirmationModal.vue";
import EmptyState from "@/components/common/EmptyState.vue";
import { can } from "@/helpers/permissionHelper";

const router = useRouter();
const periodStore = useAttendancePeriodStore();
const { paginatedPeriods, meta, loading, error } = storeToRefs(periodStore);
const toast = useToast();
const selectedPeriod = ref(null);

const periods = computed(() => paginatedPeriods.value || periodStore.periods || []);

// Create modal
const isCreateModalOpen = ref(false);
const createForm = ref({
    start_date: "",
    end_date: "",
    cutoff_date: "",
});

const isSubmitting = ref(false);
const showLockConfirm = ref(false);

const readinessCounts = computed(() => {
    const summary = periodStore.readinessSummary || {};

    return {
        ready: summary.ready_count ?? summary.ready ?? 0,
        warnings: summary.warning_count ?? summary.warnings ?? 0,
        blocked: summary.blocked_count ?? summary.blocked ?? 0,
    };
});

const selectPeriod = async (period) => {
    selectedPeriod.value = period;
    try {
        await periodStore.fetchReadiness(period);
    } catch (error) {
        toast.error(
            "Failed to load readiness",
            periodStore.error || error?.response?.data?.message || "Failed to load readiness.",
        );
    }
};

// Create modal handlers
const openCreateModal = () => {
    isCreateModalOpen.value = true;
};

const closeCreateModal = () => {
    isCreateModalOpen.value = false;
    createForm.value = {
        start_date: "",
        end_date: "",
        cutoff_date: "",
    };
};

const submitCreateForm = async () => {
    isSubmitting.value = true;
    try {
        await periodStore.createPeriod(createForm.value);
        toast.success("Created", "Attendance period has been created successfully.");
        closeCreateModal();
        await fetchData();
    } catch (error) {
        toast.error(
            "Failed to create",
            periodStore.error || error?.response?.data?.message || "Failed to create attendance period.",
        );
    } finally {
        isSubmitting.value = false;
    }
};

const fetchData = async () => {
    await periodStore.fetchAllPaginated();
};

const handleLockPeriod = () => {
    showLockConfirm.value = true;
};

const confirmLockPeriod = async () => {
    try {
        await periodStore.lockPeriod(selectedPeriod.value.id);
        toast.success("Locked", "Attendance period has been locked.");
        selectedPeriod.value.status = "locked";
        showLockConfirm.value = false;
        await fetchData();
    } catch (error) {
        toast.error("Failed to lock", periodStore.error || "Failed to lock attendance period.");
    }
};

const handleGeneratePayroll = () => {
    if (!selectedPeriod.value || selectedPeriod.value.status !== "review") return;
    router.push({
        name: "admin.payroll.create",
        query: { salary_month: selectedPeriod.value.month },
    });
};

onMounted(async () => {
    try {
        await periodStore.fetchAllPaginated();
    } catch (error) {
        toast.error(
            "Failed to load attendance periods",
            periodStore.error || error?.response?.data?.message || "Failed to load periods.",
        );
    }
});
</script>
