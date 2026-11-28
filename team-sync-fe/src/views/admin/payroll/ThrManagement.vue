<script setup>
import { onMounted, ref } from "vue";
import { storeToRefs } from "pinia";
import { Gift, Check, Plus, DollarSign, Users, AlertCircle } from "lucide-vue-next";
import { useThrStore } from "@/stores/thr";
import { formatDateShort } from "@/utils/dateUtils";
import Pagination from "@/components/admin/team/Pagination.vue";
import EmptyState from "@/components/common/EmptyState.vue";
import ModalWrapper from "@/components/common/ModalWrapper.vue";
import ConfirmationModal from "@/components/common/ConfirmationModal.vue";
import { useToast } from "@/composables/useToast";
import { can } from "@/helpers/permissionHelper";

const store = useThrStore();
const { thrPayrolls, yearSummary, simulation, meta, loading } = storeToRefs(store);
const toast = useToast();

const selectedYear = ref(new Date().getFullYear());
const showGenerateModal = ref(false);
const showSimulationModal = ref(false);
const showPaymentModal = ref(false);
const selectedThr = ref(null);
const paymentDate = ref("");

// Confirmation dialog state
const showConfirmDialog = ref(false);
const confirmTitle = ref("");
const confirmMessage = ref("");
const confirmText = ref("Confirm");
const confirmAction = ref(null);
const confirming = ref(false);
const runConfirmation = async () => {
    if (confirming.value) return;
    confirming.value = true;
    try {
        await confirmAction.value?.();
        showConfirmDialog.value = false;
    } finally {
        confirming.value = false;
    }
};

const generateForm = ref({
    religion_event: "",
    year: new Date().getFullYear(),
    religion_holiday_date: "",
    notes: "",
});

const religionEvents = [
    { value: "idul_fitri", label: "Idul Fitri (Islam)" },
    { value: "natal", label: "Natal / Christmas (Kristen/Katolik)" },
    { value: "nyepi", label: "Nyepi (Hindu)" },
    { value: "waisak", label: "Waisak (Buddha)" },
    { value: "imlek", label: "Imlek (Konghucu)" },
];

const statusColors = {
    draft: "bg-[var(--color-surface-overlay)] text-brand-dark border border-brand-border",
    processing: "bg-[var(--color-surface-overlay)] text-brand-dark border border-brand-border",
    pending: "bg-warning-50 text-warning-700",
    approved: "bg-success-50 text-success-700",
    paid: "bg-success-50 text-success-700",
};
onMounted(async () => {
    await fetchData();
});

async function fetchData() {
    await Promise.all([
        store.fetchThrPayrolls({ year: selectedYear.value }),
        store.fetchYearSummary(selectedYear.value),
    ]);
}

async function handleYearChange() {
    await fetchData();
}

async function handleSimulate() {
    if (!generateForm.value.religion_event || !generateForm.value.religion_holiday_date) {
        toast.error("Please fill in religion event and holiday date");
        return;
    }
    try {
        await store.simulate({
            religion_event: generateForm.value.religion_event,
            year: generateForm.value.year,
            religion_holiday_date: generateForm.value.religion_holiday_date,
        });
        showSimulationModal.value = true;
    } catch (_e) {
        toast.error(store.error || "Simulation failed");
    }
}

async function handleGenerate() {
    try {
        const result = await store.generate(generateForm.value);
        toast.success(result.message || "THR generated successfully");
        showGenerateModal.value = false;
        showSimulationModal.value = false;
        resetForm();
        await fetchData();
    } catch (_e) {
        toast.error(store.error || "Generation failed");
    }
}

async function handleApprove(thr) {
    if (confirming.value) return;
    confirmTitle.value = "Approve THR";
    confirmMessage.value = `Approve THR ${thr.event_label} ${thr.year}?`;
    confirmText.value = "Approve";
    confirmAction.value = async () => {
        try {
            const result = await store.approve(thr.id);
            toast.success(result.message || "THR approved");
            await fetchData();
        } catch (_e) {
            toast.error(store.error || "Approval failed");
        }
    };
    showConfirmDialog.value = true;
}

async function handleReopen(thr) {
    if (confirming.value) return;
    confirmTitle.value = "Reopen THR";
    confirmMessage.value = `Reopen THR ${thr.event_label} ${thr.year}? This will move it back to pending status and require re-approval.`;
    confirmText.value = "Reopen";
    confirmAction.value = async () => {
        try {
            const result = await store.reopenThr(thr.id);
            toast.success(result.message || "THR reopened");
            await fetchData();
        } catch (_e) {
            toast.error(store.error || "Reopen failed");
        }
    };
    showConfirmDialog.value = true;
}

function openPaymentModal(thr) {
    selectedThr.value = thr;
    paymentDate.value = new Date().toISOString().split("T")[0];
    showPaymentModal.value = true;
}

async function handleMarkAsPaid() {
    if (!selectedThr.value || !paymentDate.value) return;
    try {
        const result = await store.markAsPaid(selectedThr.value.id, paymentDate.value);
        toast.success(result.message || "THR marked as paid");
        showPaymentModal.value = false;
        selectedThr.value = null;
        await fetchData();
    } catch (_e) {
        toast.error(store.error || "Failed to mark as paid");
    }
}

function resetForm() {
    generateForm.value = {
        religion_event: "",
        year: selectedYear.value,
        religion_holiday_date: "",
        notes: "",
    };
}

function formatCurrency(amount) {
    return new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", minimumFractionDigits: 0 }).format(
        amount,
    );
}

function handlePageChange(page) {
    store.fetchThrPayrolls({ year: selectedYear.value, page });
}
</script>

<template>
    <div class="space-y-6">
        <!-- Header -->
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-2xl font-bold text-brand-dark">THR Management</h1>
                <p class="text-sm text-brand-light mt-1">Tunjangan Hari Raya — Religious Holiday Bonus</p>
            </div>
            <div class="flex items-center gap-3">
                <select
                    v-model="selectedYear"
                    @change="handleYearChange"
                    aria-label="Select year"
                    class="rounded-lg border-brand-border bg-[var(--color-surface)] text-brand-dark text-sm"
                >
                    <option v-for="y in [2024, 2025, 2026, 2027]" :key="y" :value="y">{{ y }}</option>
                </select>
                <button
                    v-if="can('thr-generate')"
                    @click="showGenerateModal = true"
                    class="flex items-center gap-2 px-4 py-2 bg-primary-700 text-white rounded-lg hover:bg-primary-800 transition font-semibold text-sm"
                >
                    <Plus :size="16" />
                    Generate THR
                </button>
            </div>
        </div>

        <!-- Year Summary Cards -->
        <div v-if="yearSummary" class="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div class="bg-[var(--color-surface)] rounded-2xl border border-brand-border p-4">
                <div class="flex items-center gap-3">
                    <div class="p-2 bg-[var(--color-surface-overlay)] rounded-lg">
                        <Gift :size="20" class="text-brand-dark" />
                    </div>
                    <div>
                        <p class="text-xs text-brand-light">Total Events</p>
                        <p class="text-lg font-bold text-brand-dark tabular-nums">{{ yearSummary.total_events }}</p>
                    </div>
                </div>
            </div>
            <div class="bg-[var(--color-surface)] rounded-2xl border border-brand-border p-4">
                <div class="flex items-center gap-3">
                    <div class="p-2 bg-[var(--color-surface-overlay)] rounded-lg">
                        <Users :size="20" class="text-brand-dark" />
                    </div>
                    <div>
                        <p class="text-xs text-brand-light">Total Employees</p>
                        <p class="text-lg font-bold text-brand-dark tabular-nums">{{ yearSummary.total_employees }}</p>
                    </div>
                </div>
            </div>
            <div class="bg-[var(--color-surface)] rounded-2xl border border-brand-border p-4">
                <div class="flex items-center gap-3">
                    <div class="p-2 bg-[var(--color-surface-overlay)] rounded-lg">
                        <DollarSign :size="20" class="text-brand-dark" />
                    </div>
                    <div>
                        <p class="text-xs text-brand-light">Total THR (Gross)</p>
                        <p class="text-lg font-bold text-brand-dark tabular-nums">
                            {{ formatCurrency(yearSummary.total_thr_amount) }}
                        </p>
                    </div>
                </div>
            </div>
            <div class="bg-[var(--color-surface)] rounded-2xl border border-brand-border p-4">
                <div class="flex items-center gap-3">
                    <div class="p-2 bg-[var(--color-surface-overlay)] rounded-lg">
                        <DollarSign :size="20" class="text-brand-dark" />
                    </div>
                    <div>
                        <p class="text-xs text-brand-light">Total Net</p>
                        <p class="text-lg font-bold text-brand-dark tabular-nums">
                            {{ formatCurrency(yearSummary.total_net_amount) }}
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <!-- THR Payrolls Table -->
        <div class="bg-[var(--color-surface)] rounded-2xl border border-brand-border overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-[var(--color-surface-overlay)] border-b border-brand-border">
                        <tr>
                            <th class="px-4 py-3 text-left font-medium text-brand-light">Event</th>
                            <th class="px-4 py-3 text-left font-medium text-brand-light">Year</th>
                            <th class="px-4 py-3 text-left font-medium text-brand-light">Holiday Date</th>
                            <th class="px-4 py-3 text-left font-medium text-brand-light">Payment Deadline</th>
                            <th class="px-4 py-3 text-left font-medium text-brand-light">Employees</th>
                            <th class="px-4 py-3 text-left font-medium text-brand-light">Total Net</th>
                            <th class="px-4 py-3 text-left font-medium text-brand-light">Status</th>
                            <th class="px-4 py-3 text-left font-medium text-brand-light">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-brand-border">
                        <tr
                            v-for="thr in thrPayrolls"
                            :key="thr.id"
                            class="hover:bg-[var(--color-surface-overlay)] transition-colors"
                        >
                            <td class="px-4 py-3 font-medium text-brand-dark">{{ thr.event_label }}</td>
                            <td class="px-4 py-3 text-brand-light">{{ thr.year }}</td>
                            <td class="px-4 py-3 text-brand-light">{{ formatDateShort(thr.religion_holiday_date) }}</td>
                            <td class="px-4 py-3 text-brand-light">{{ formatDateShort(thr.payment_deadline) }}</td>
                            <td class="px-4 py-3 text-brand-light">{{ thr.total_employees }}</td>
                            <td class="px-4 py-3 font-medium text-brand-dark tabular-nums">
                                {{ formatCurrency(thr.total_net_amount) }}
                            </td>
                            <td class="px-4 py-3">
                                <span :class="['px-2 py-1 rounded-full text-xs font-medium', statusColors[thr.status]]">
                                    {{ thr.status }}
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex items-center gap-2">
                                    <router-link
                                        :to="{ name: 'admin.payroll.thr.detail', params: { id: thr.id } }"
                                        class="text-brand-primary hover:text-indigo-800 text-xs font-medium"
                                    >
                                        View
                                    </router-link>
                                    <button
                                        v-if="thr.status === 'pending' && can('thr-approve')"
                                        @click="handleApprove(thr)"
                                        class="cursor-pointer text-success-700 hover:text-success-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                                        aria-label="Approve THR"
                                    >
                                        <Check :size="16" />
                                    </button>
                                    <button
                                        v-if="thr.status === 'approved' && can('thr-process')"
                                        @click="openPaymentModal(thr)"
                                        class="text-success-700 hover:text-success-800 text-xs font-medium cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                                    >
                                        Mark Paid
                                    </button>
                                    <button
                                        v-if="
                                            (thr.status === 'approved' || thr.status === 'paid') && can('thr-approve')
                                        "
                                        @click="handleReopen(thr)"
                                        class="text-warning-700 hover:text-warning-800 text-xs font-medium cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                                    >
                                        Reopen
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <EmptyState
                v-if="!loading && thrPayrolls.length === 0"
                title="Data THR kosong"
                description="Generate THR untuk hari raya keagamaan."
            />
        </div>

        <Pagination v-if="meta && meta.last_page > 1" :meta="meta" @page-change="handlePageChange" />

        <!-- Generate Modal -->
        <ModalWrapper :show="showGenerateModal" title="Generate THR" @close="showGenerateModal = false">
            <div class="space-y-4 p-4">
                <div>
                    <label class="block text-sm font-medium text-brand-dark mb-1">Religion Event</label>
                    <select
                        v-model="generateForm.religion_event"
                        class="w-full rounded-lg border-brand-border bg-[var(--color-surface)] text-brand-dark"
                    >
                        <option value="">Select event...</option>
                        <option v-for="event in religionEvents" :key="event.value" :value="event.value">
                            {{ event.label }}
                        </option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-brand-dark mb-1">Year</label>
                    <input
                        v-model.number="generateForm.year"
                        type="number"
                        class="w-full rounded-lg border-brand-border bg-[var(--color-surface)] text-brand-dark"
                    />
                </div>
                <div>
                    <label class="block text-sm font-medium text-brand-dark mb-1">Holiday Date</label>
                    <input
                        v-model="generateForm.religion_holiday_date"
                        type="date"
                        class="w-full rounded-lg border-brand-border bg-[var(--color-surface)] text-brand-dark"
                    />
                </div>
                <div>
                    <label class="block text-sm font-medium text-brand-dark mb-1">Notes (optional)</label>
                    <textarea
                        v-model="generateForm.notes"
                        rows="2"
                        class="w-full rounded-lg border-brand-border bg-[var(--color-surface)] text-brand-dark"
                    ></textarea>
                </div>
                <div class="flex justify-end gap-3 pt-2">
                    <button
                        @click="handleSimulate"
                        :disabled="loading"
                        class="px-4 py-2 border border-brand-border text-brand-dark rounded-lg hover:bg-[var(--color-surface-overlay)] transition"
                    >
                        Preview / Simulate
                    </button>
                    <button
                        @click="handleGenerate"
                        :disabled="loading"
                        class="px-4 py-2 bg-primary-700 text-white rounded-lg hover:bg-primary-800 transition font-semibold"
                    >
                        Generate THR
                    </button>
                </div>
            </div>
        </ModalWrapper>

        <!-- Simulation Results Modal -->
        <ModalWrapper :show="showSimulationModal" title="THR Simulation Preview" @close="showSimulationModal = false">
            <div v-if="simulation" class="p-4 space-y-4">
                <p class="text-sm text-brand-dark" role="status">{{ simulation.calculation_notice }}</p>
                <div class="grid grid-cols-3 gap-4">
                    <div class="text-center p-3 bg-success-50 rounded-lg">
                        <p class="text-xs text-brand-light">Eligible</p>
                        <p class="text-xl font-bold text-success-700 tabular-nums">{{ simulation.eligible_count }}</p>
                    </div>
                    <div class="text-center p-3 bg-danger-50 rounded-lg">
                        <p class="text-xs text-brand-light">Ineligible</p>
                        <p class="text-xl font-bold text-danger-700 tabular-nums">{{ simulation.ineligible_count }}</p>
                    </div>
                    <div class="text-center p-3 bg-[var(--color-surface-muted)] rounded-lg">
                        <p class="text-xs text-brand-light">Total Gross</p>
                        <p class="text-lg font-bold text-brand-dark tabular-nums">
                            {{ formatCurrency(simulation.total_gross_amount) }}
                        </p>
                    </div>
                </div>

                <div class="border-t pt-3">
                    <p class="text-sm font-medium mb-2">Payment Deadline: {{ simulation.payment_deadline }}</p>
                    <p class="text-sm text-brand-light">
                        Total Gross:
                        <span class="tabular-nums">{{ formatCurrency(simulation.total_gross_amount) }}</span>
                    </p>
                    <p class="text-sm text-brand-dark">
                        Tax and net pay are calculated after generation using the complete tax period.
                    </p>
                </div>

                <div class="flex justify-end gap-3 pt-2">
                    <button @click="showSimulationModal = false" class="px-4 py-2 border rounded-lg">Close</button>
                    <button
                        @click="handleGenerate"
                        :disabled="loading"
                        class="px-4 py-2 bg-brand-primary text-white rounded-lg hover:brightness-110"
                    >
                        Confirm & Generate
                    </button>
                </div>
            </div>
        </ModalWrapper>

        <!-- Payment Modal -->
        <ModalWrapper :show="showPaymentModal" title="Mark THR as Paid" @close="showPaymentModal = false">
            <div class="p-4 space-y-4">
                <p class="text-sm text-brand-dark">
                    Mark
                    <strong>{{ selectedThr?.event_label }} {{ selectedThr?.year }}</strong>
                    as paid for
                    <strong>{{ selectedThr?.total_employees }}</strong>
                    employees.
                </p>
                <div>
                    <label class="block text-sm font-medium text-brand-dark mb-1">Payment Date</label>
                    <input
                        v-model="paymentDate"
                        type="date"
                        class="w-full rounded-lg border-brand-border bg-[var(--color-surface)] text-brand-dark"
                    />
                </div>
                <div class="flex items-center gap-2 p-3 bg-warning-50 rounded-lg">
                    <AlertCircle :size="16" class="text-warning-700" />
                    <p class="text-xs text-warning-700">
                        This will send notifications to all {{ selectedThr?.total_employees }} employees.
                    </p>
                </div>
                <div class="flex justify-end gap-3">
                    <button @click="showPaymentModal = false" class="px-4 py-2 border rounded-lg">Cancel</button>
                    <button
                        @click="handleMarkAsPaid"
                        :disabled="loading"
                        class="px-4 py-2 bg-emerald-600 text-white rounded-lg hover:bg-emerald-700"
                    >
                        Confirm Payment
                    </button>
                </div>
            </div>
        </ModalWrapper>
    </div>

    <!-- Confirmation Dialog -->
    <ConfirmationModal
        :show="showConfirmDialog"
        :loading="confirming"
        :title="confirmTitle"
        :message="confirmMessage"
        :confirm-text="confirmText"
        cancel-text="Cancel"
        type="info"
        @confirm="runConfirmation"
        @cancel="showConfirmDialog = false"
    />
</template>
