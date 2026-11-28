<template>
    <div class="attendance-settings-container p-3 sm:p-4 md:p-6 lg:p-8">
        <div class="max-w-7xl mx-auto space-y-6">
            <header class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4">
                <div>
                    <p class="text-brand-light text-sm">
                        Configure global attendance rules, grace periods, and manage holiday schedules across the
                        organization.
                    </p>
                </div>
            </header>

            <!-- Tabs Navigation -->
            <nav v-if="tabs.length" class="flex gap-6 border-b border-brand-border" aria-label="Tabs">
                <button
                    v-for="tab in tabs"
                    type="button"
                    :aria-current="activeTab === tab ? 'page' : undefined"
                    @click="activeTab = tab"
                    class="relative cursor-pointer pb-3 text-sm font-semibold transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                >
                    {{ tab }}
                    <span
                        class="absolute bottom-0 left-0 w-full h-[2px] transition-all duration-200"
                        :class="activeTab === tab ? 'bg-brand-primary' : 'bg-transparent'"
                    ></span>
                </button>
            </nav>

            <transition name="fade" mode="out-in">
                <section
                    v-if="activeTab === 'Attendance Policies'"
                    key="policies"
                    class="grid gap-4 md:grid-cols-2 lg:grid-cols-3 rounded-2xl border border-brand-border bg-[var(--color-surface)] p-6 shadow-sm"
                >
                    <div
                        v-if="policyStore.loading"
                        class="text-brand-light p-8 flex justify-center w-full col-span-full"
                    >
                        Loading policies...
                    </div>
                    <div
                        v-else-if="policyStore.error"
                        class="text-red-600 p-8 flex justify-center w-full col-span-full"
                    >
                        {{ policyStore.error }}
                    </div>

                    <template v-else>
                        <div
                            v-for="policy in policyStore.policies"
                            :key="policy.id"
                            class="policy-card group p-5 border border-brand-border rounded-2xl bg-[var(--color-surface)] hover:ring-2 hover:ring-brand-primary/20 transition-all duration-200"
                        >
                            <div class="flex justify-between items-start mb-4">
                                <h3 class="text-lg font-semibold text-brand-dark capitalize">
                                    {{ policy.employment_type.replace("_", " ") }}
                                </h3>
                                <span
                                    class="px-2 py-1 text-xs font-semibold rounded-full text-brand-light"
                                    style="background-color: var(--color-surface-muted)"
                                >
                                    Policy
                                </span>
                            </div>

                            <div class="space-y-3 text-sm">
                                <div class="flex justify-between items-center border-b border-brand-border pb-2">
                                    <span class="text-brand-light">Work Hours</span>
                                    <span class="font-medium text-brand-dark">
                                        {{ policy.work_start_time.substring(0, 5) }} -
                                        {{ policy.work_end_time.substring(0, 5) }}
                                    </span>
                                </div>
                                <div class="flex justify-between items-center border-b border-brand-border pb-2">
                                    <span class="text-brand-light">Late Grace Period</span>
                                    <span class="font-medium text-brand-dark">
                                        {{ policy.late_grace_minutes }} mins
                                    </span>
                                </div>
                                <div class="flex justify-between items-center border-b border-brand-border pb-2">
                                    <span class="text-brand-light">Half Day Min</span>
                                    <span class="font-medium text-brand-dark">
                                        {{ policy.half_day_min_hours }} hours
                                    </span>
                                </div>
                                <div class="flex justify-between items-center border-b border-brand-border pb-2">
                                    <span class="text-brand-light">Required Work Days</span>
                                    <span class="font-medium text-brand-dark">
                                        {{ policy.work_days_per_week }} days/week
                                    </span>
                                </div>
                            </div>

                            <button
                                v-if="can('settings-hr-manage')"
                                class="w-full mt-8 py-3 rounded-xl border border-brand-border text-sm tracking-wide font-medium text-brand-dark transition-all focus:outline-none focus:ring-2 focus:ring-brand-primary"
                                style="background-color: var(--color-surface-muted)"
                                type="button"
                                @click="openPolicyModal(policy)"
                            >
                                Edit Policy
                            </button>
                        </div>
                    </template>
                </section>
                <section
                    v-else-if="activeTab === 'Leave Entitlements'"
                    key="entitlements"
                    class="relative z-10 space-y-6 rounded-2xl border border-brand-border p-6 shadow-sm"
                    style="background-color: var(--color-surface)"
                >
                    <div class="flex justify-between items-center">
                        <h2 class="text-lg font-bold text-brand-dark">Leave Quotas & Rules</h2>
                    </div>

                    <div v-if="entitlementStore.loading" class="text-brand-light p-8 flex justify-center w-full">
                        Loading entitlements...
                    </div>
                    <div v-else-if="entitlementStore.error" class="text-red-600 p-8 flex justify-center w-full">
                        {{ entitlementStore.error }}
                    </div>

                    <div v-else v-for="(group, type) in entitlementStore.groupedEntitlements" :key="type" class="mb-6">
                        <h3 class="text-base font-semibold capitalize mb-3 text-brand-dark">
                            {{ type.replace("_", " ") }}
                        </h3>
                        <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                            <div
                                v-for="entitlement in group"
                                :key="entitlement.id"
                                class="policy-card p-4 border border-brand-border rounded-2xl hover:ring-2 hover:ring-brand-primary/20 transition-all duration-200"
                                style="background-color: var(--color-surface)"
                            >
                                <div class="flex justify-between items-start mb-3">
                                    <h4 class="text-base font-semibold text-brand-dark capitalize">
                                        {{ entitlement.leave_type.replace("_", " ") }}
                                    </h4>
                                    <span
                                        v-if="!entitlement.is_eligible"
                                        class="px-2 py-0.5 text-[10px] font-semibold uppercase rounded-full border border-danger-200 bg-danger-50 text-danger-700"
                                    >
                                        Ineligible
                                    </span>
                                    <span
                                        v-else-if="entitlement.is_paid"
                                        class="px-2 py-0.5 text-[10px] font-semibold uppercase rounded-full border border-success-200 bg-success-50 text-success-700"
                                    >
                                        Paid
                                    </span>
                                    <span
                                        v-else
                                        class="px-2 py-0.5 text-[10px] font-semibold uppercase rounded-full border border-warning-200 bg-warning-50 text-warning-700"
                                    >
                                        Unpaid
                                    </span>
                                </div>

                                <div class="space-y-2 text-sm">
                                    <div class="flex justify-between items-center border-b border-brand-border pb-2">
                                        <span class="text-brand-light">Quota</span>
                                        <span
                                            class="font-medium text-brand-dark"
                                            v-if="
                                                entitlement.quota_scope === 'unlimited' ||
                                                entitlement.quota_scope === 'unpaid'
                                            "
                                        >
                                            Unlimited
                                        </span>
                                        <span class="font-medium text-brand-dark" v-else>
                                            {{ entitlement.quota_days }} days ({{ entitlement.quota_scope }})
                                        </span>
                                    </div>
                                    <div
                                        class="flex justify-between items-center border-b border-brand-border pb-2"
                                        v-if="entitlement.carry_over_max_days > 0"
                                    >
                                        <span class="text-brand-light">Max Carry Over</span>
                                        <span class="font-medium text-brand-dark">
                                            {{ entitlement.carry_over_max_days }} days
                                        </span>
                                    </div>
                                    <div class="flex justify-between items-center border-b border-brand-border pb-2">
                                        <span class="text-brand-light">Requires Proof</span>
                                        <span
                                            class="font-medium"
                                            :class="
                                                entitlement.requires_attachment ? 'text-danger-700' : 'text-brand-light'
                                            "
                                        >
                                            {{ entitlement.requires_attachment ? "Yes" : "No" }}
                                        </span>
                                    </div>
                                </div>

                                <button
                                    v-if="can('settings-hr-manage')"
                                    class="w-full mt-6 py-2 rounded-lg border border-brand-border text-xs tracking-wide font-medium text-brand-dark transition-all"
                                    style="background-color: var(--color-surface-muted)"
                                    type="button"
                                    @click="openEntitlementModal(entitlement)"
                                >
                                    Edit Rules
                                </button>
                            </div>
                        </div>
                    </div>
                </section>

                <section
                    v-else-if="activeTab === 'Holiday Calendars' && can('settings-hr-manage')"
                    key="holidays"
                    class="relative z-10 space-y-6 rounded-2xl border border-brand-border bg-[var(--color-surface)] p-6 shadow-sm"
                >
                    <div class="flex justify-between items-center">
                        <h2 class="text-2xl font-light">Upcoming Holidays</h2>
                        <button
                            class="cursor-pointer rounded-lg border border-brand-border bg-[var(--color-surface)] px-4 py-2.5 text-sm font-medium text-brand-dark transition-colors hover:bg-[var(--color-surface-overlay)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                            type="button"
                            @click="openHolidayModal()"
                        >
                            + Add Holiday
                        </button>
                    </div>

                    <div class="overflow-x-auto rounded-2xl border border-brand-border">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="border-b border-brand-border">
                                    <th
                                        class="p-4 text-left text-xs font-semibold text-brand-light uppercase tracking-wide"
                                    >
                                        Holiday Name
                                    </th>
                                    <th
                                        class="p-4 text-left text-xs font-semibold text-brand-light uppercase tracking-wide"
                                    >
                                        Date
                                    </th>
                                    <th
                                        class="p-4 text-left text-xs font-semibold text-brand-light uppercase tracking-wide"
                                    >
                                        Type
                                    </th>
                                    <th
                                        class="p-4 text-right text-xs font-semibold text-brand-light uppercase tracking-wide"
                                    >
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[var(--border-color)]">
                                <tr
                                    v-if="holidayStore.error"
                                    class="text-center text-danger-700 bg-[var(--color-surface-muted)]"
                                >
                                    <td colspan="4" class="p-8 font-light flex items-center justify-center gap-2">
                                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                                stroke-width="2"
                                                d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"
                                            ></path>
                                        </svg>
                                        Failed to load holidays. The service might be temporarily unavailable.
                                    </td>
                                </tr>
                                <tr v-else-if="holidayStore.loading" class="text-center">
                                    <td
                                        colspan="4"
                                        class="p-8 font-light italic flex items-center justify-center gap-2 text-brand-light"
                                    >
                                        <svg
                                            class="animate-spin w-5 h-5 text-brand-dark"
                                            xmlns="http://www.w3.org/2000/svg"
                                            fill="none"
                                            viewBox="0 0 24 24"
                                        >
                                            <circle
                                                class="opacity-25"
                                                cx="12"
                                                cy="12"
                                                r="10"
                                                stroke="currentColor"
                                                stroke-width="4"
                                            ></circle>
                                            <path
                                                class="opacity-75"
                                                fill="currentColor"
                                                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                                            ></path>
                                        </svg>
                                        Loading holidays...
                                    </td>
                                </tr>
                                <tr v-else-if="!holidayStore.paginatedHolidays?.length" class="text-center">
                                    <td colspan="4" class="p-8 font-light italic text-brand-light">
                                        Belum ada hari libur yang dikonfigurasi.
                                    </td>
                                </tr>
                                <tr
                                    v-else
                                    v-for="holiday in holidayStore.paginatedHolidays"
                                    :key="holiday.id"
                                    class="hover:bg-[var(--color-surface-muted)] transition-colors"
                                >
                                    <td class="p-4 font-medium text-brand-dark">
                                        {{ holiday.name || holiday.description }}
                                    </td>
                                    <td class="p-4 text-sm text-brand-light">{{ holiday.date }}</td>
                                    <td class="p-4">
                                        <span
                                            class="px-2 py-1 text-xs rounded-full font-semibold border"
                                            :class="getHolidayTypeColor(holiday.type)"
                                        >
                                            {{ formatHolidayType(holiday.type) }}
                                        </span>
                                    </td>
                                    <td class="p-4 text-right">
                                        <button
                                            class="text-sm text-brand-light hover:text-brand-dark transition-colors"
                                            type="button"
                                            @click="openHolidayModal(holiday)"
                                        >
                                            Edit
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </transition>
        </div>

        <ModalWrapper :show="isPolicyModalOpen" title="Edit Attendance Policy" maxWidth="2xl" @close="closePolicyModal">
            <form class="space-y-5" @submit.prevent="submitPolicyForm">
                <p class="text-sm text-brand-light mb-2">
                    Editing policy for
                    <span class="font-semibold text-brand-dark">
                        {{ formatLabel(selectedPolicy?.employment_type) }}
                    </span>
                    .
                </p>

                <div class="grid gap-4 md:grid-cols-2">
                    <Input
                        label="Work Start Time"
                        type="time"
                        :step="1"
                        v-model="policyForm.work_start_time"
                        required
                    />
                    <Input label="Work End Time" type="time" :step="1" v-model="policyForm.work_end_time" required />
                    <Input
                        label="Work Days Per Week"
                        type="number"
                        :min="1"
                        :max="7"
                        v-model="policyForm.work_days_per_week"
                        required
                    />
                    <Input
                        label="Late Grace Minutes"
                        type="number"
                        :min="0"
                        :max="120"
                        v-model="policyForm.late_grace_minutes"
                        required
                    />
                    <Input
                        label="Half Day Minimum Hours"
                        type="number"
                        :min="0"
                        :max="12"
                        :step="0.25"
                        v-model="policyForm.half_day_min_hours"
                        required
                    />
                    <Input
                        label="Warning Absent %"
                        type="number"
                        :min="0"
                        :max="100"
                        :step="0.01"
                        v-model="policyForm.warning_absent_pct"
                        required
                    />
                </div>

                <div>
                    <label class="block text-sm font-semibold text-brand-dark mb-3">Default Working Weekdays</label>
                    <div class="grid gap-2 sm:grid-cols-2 md:grid-cols-4">
                        <label
                            v-for="day in weekdays"
                            :key="day.value"
                            class="flex items-center gap-2 text-sm text-brand-dark border border-brand-border rounded-lg px-3 py-2"
                        >
                            <input
                                v-model="policyForm.default_working_weekdays"
                                type="checkbox"
                                :value="day.value"
                                class="rounded"
                            />
                            {{ day.label }}
                        </label>
                    </div>
                </div>

                <div class="flex gap-3 pt-2">
                    <button
                        type="button"
                        :disabled="isSubmittingPolicy"
                        class="flex-1 rounded-xl border border-brand-border px-4 py-3 text-sm font-semibold text-brand-dark transition-colors disabled:cursor-not-allowed disabled:opacity-50 hover:border-brand-primary"
                        @click="closePolicyModal"
                    >
                        Cancel
                    </button>
                    <button
                        v-if="can('settings-hr-manage')"
                        type="submit"
                        :disabled="isSubmittingPolicy"
                        class="flex-1 rounded-xl bg-brand-primary px-4 py-3 text-sm font-semibold text-white transition-opacity disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{ isSubmittingPolicy ? "Saving..." : "Save Policy" }}
                    </button>
                </div>
            </form>
        </ModalWrapper>

        <ModalWrapper
            :show="isEntitlementModalOpen"
            title="Edit Leave Entitlement"
            maxWidth="2xl"
            @close="closeEntitlementModal"
        >
            <form class="space-y-5" @submit.prevent="submitEntitlementForm">
                <p class="text-sm text-brand-light mb-2">
                    Editing
                    <span class="font-semibold text-brand-dark">
                        {{ formatLabel(selectedEntitlement?.leave_type) }}
                    </span>
                    for
                    <span class="font-semibold text-brand-dark">
                        {{ formatLabel(selectedEntitlement?.employment_type) }}
                    </span>
                    .
                </p>

                <div class="grid gap-3 md:grid-cols-3">
                    <label
                        class="flex items-center gap-2 text-sm text-brand-dark border border-brand-border rounded-lg px-3 py-2"
                    >
                        <input v-model="entitlementForm.is_eligible" type="checkbox" class="rounded" />
                        Eligible
                    </label>
                    <label
                        class="flex items-center gap-2 text-sm text-brand-dark border border-brand-border rounded-lg px-3 py-2"
                    >
                        <input v-model="entitlementForm.is_paid" type="checkbox" class="rounded" />
                        Paid Leave
                    </label>
                    <label
                        class="flex items-center gap-2 text-sm text-brand-dark border border-brand-border rounded-lg px-3 py-2"
                    >
                        <input v-model="entitlementForm.requires_reason" type="checkbox" class="rounded" />
                        Requires Reason
                    </label>
                    <label
                        class="flex items-center gap-2 text-sm text-brand-dark border border-brand-border rounded-lg px-3 py-2"
                    >
                        <input v-model="entitlementForm.requires_attachment" type="checkbox" class="rounded" />
                        Requires Proof
                    </label>
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <Select
                        label="Quota Scope"
                        v-model="entitlementForm.quota_scope"
                        :options="[
                            { value: 'annual', label: 'Annual' },
                            { value: 'per_occurrence', label: 'Per Occurrence' },
                            { value: 'unlimited', label: 'Unlimited' },
                            { value: 'unpaid', label: 'Unpaid' },
                        ]"
                    />
                    <Input label="Quota Days" type="number" :min="0" :step="0.5" v-model="entitlementForm.quota_days" />
                    <Input
                        label="Carry Over Max Days"
                        type="number"
                        :min="0"
                        v-model="entitlementForm.carry_over_max_days"
                    />
                    <Input
                        label="Max Attachment Size (KB)"
                        type="number"
                        :min="0"
                        v-model="entitlementForm.max_attachment_size_kb"
                    />
                </div>

                <div>
                    <Input
                        label="Allowed MIME Types"
                        type="text"
                        v-model="allowedMimeTypesInput"
                        placeholder="image/jpeg, image/png, application/pdf"
                    />
                    <p class="mt-1 text-xs text-brand-light">
                        Separate MIME types with commas. Leave blank for no restriction.
                    </p>
                </div>

                <div class="flex gap-3 pt-2">
                    <button
                        type="button"
                        :disabled="isSubmittingEntitlement"
                        class="flex-1 rounded-xl border border-brand-border px-4 py-3 text-sm font-semibold text-brand-dark transition-colors disabled:cursor-not-allowed disabled:opacity-50 hover:border-brand-primary"
                        @click="closeEntitlementModal"
                    >
                        Cancel
                    </button>
                    <button
                        v-if="can('settings-hr-manage')"
                        type="submit"
                        :disabled="isSubmittingEntitlement"
                        class="flex-1 rounded-xl bg-brand-primary px-4 py-3 text-sm font-semibold text-white transition-opacity disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{ isSubmittingEntitlement ? "Saving..." : "Save Rules" }}
                    </button>
                </div>
            </form>
        </ModalWrapper>

        <ModalWrapper
            :show="isHolidayModalOpen"
            :title="selectedHoliday ? 'Edit Holiday' : 'Add Holiday'"
            maxWidth="md"
            @close="closeHolidayModal"
        >
            <form class="space-y-4" @submit.prevent="submitHolidayForm">
                <Input label="Date" type="date" v-model="holidayForm.date" required />
                <Input
                    label="Name"
                    type="text"
                    v-model="holidayForm.name"
                    placeholder="e.g., Independence Day"
                    required
                />
                <Select
                    label="Type"
                    v-model="holidayForm.type"
                    required
                    :options="[
                        { value: 'national_holiday', label: 'National Holiday' },
                        { value: 'collective_leave', label: 'Collective Leave (Cuti Bersama)' },
                    ]"
                />
                <div>
                    <Input
                        label="Applies To"
                        type="text"
                        v-model="holidayAppliesToInput"
                        placeholder="Optional, comma separated"
                    />
                    <p class="mt-1 text-xs text-brand-light">Leave blank to apply company-wide.</p>
                </div>

                <div class="flex gap-3 pt-2">
                    <button
                        type="button"
                        :disabled="isSubmittingHoliday"
                        class="flex-1 rounded-xl border border-brand-border px-4 py-3 text-sm font-semibold text-brand-dark transition-colors disabled:cursor-not-allowed disabled:opacity-50 hover:border-brand-primary"
                        @click="closeHolidayModal"
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        :disabled="isSubmittingHoliday"
                        class="flex-1 rounded-xl bg-brand-dark px-4 py-3 text-sm font-semibold text-white transition-opacity disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{ isSubmittingHoliday ? "Saving..." : selectedHoliday ? "Update Holiday" : "Create Holiday" }}
                    </button>
                </div>
            </form>
        </ModalWrapper>
    </div>
</template>

<script setup>
import { computed, ref, onMounted, watch } from "vue";
import ModalWrapper from "@/components/common/ModalWrapper.vue";
import Input from "@/components/common/form/Input.vue";
import Select from "@/components/common/form/Select.vue";
import { useHolidayCalendarStore } from "@/stores/holidayCalendar";
import { useAttendancePolicyStore } from "@/stores/attendancePolicy";
import { useLeaveEntitlementStore } from "@/stores/leaveEntitlement";
import { useToast } from "@/composables/useToast";
import { can } from "@/helpers/permissionHelper";

const tabs = computed(() =>
    [
        can("settings-hr-manage") ? "Attendance Policies" : null,
        "Leave Entitlements",
        can("settings-hr-manage") ? "Holiday Calendars" : null,
    ].filter(Boolean),
);
const activeTab = ref(tabs.value[0] || "");
watch(tabs, (availableTabs) => {
    if (!availableTabs.includes(activeTab.value)) activeTab.value = availableTabs[0] || "";
});
const holidayStore = useHolidayCalendarStore();
const policyStore = useAttendancePolicyStore();
const entitlementStore = useLeaveEntitlementStore();
const toast = useToast();

const weekdays = [
    { value: "monday", label: "Monday" },
    { value: "tuesday", label: "Tuesday" },
    { value: "wednesday", label: "Wednesday" },
    { value: "thursday", label: "Thursday" },
    { value: "friday", label: "Friday" },
    { value: "saturday", label: "Saturday" },
    { value: "sunday", label: "Sunday" },
];

const selectedPolicy = ref(null);
const selectedEntitlement = ref(null);
const selectedHoliday = ref(null);
const isPolicyModalOpen = ref(false);
const isEntitlementModalOpen = ref(false);
const isHolidayModalOpen = ref(false);
const isSubmittingPolicy = ref(false);
const isSubmittingEntitlement = ref(false);
const isSubmittingHoliday = ref(false);
const allowedMimeTypesInput = ref("");
const holidayAppliesToInput = ref("");

const policyForm = ref({
    work_start_time: "",
    work_end_time: "",
    work_days_per_week: 5,
    default_working_weekdays: [],
    late_grace_minutes: 0,
    half_day_min_hours: 4,
    warning_absent_pct: 0,
});

const entitlementForm = ref({
    is_eligible: true,
    is_paid: false,
    quota_scope: "annual",
    quota_days: 0,
    carry_over_max_days: 0,
    requires_attachment: false,
    requires_reason: false,
    allowed_mime_types: [],
    max_attachment_size_kb: null,
});

const holidayForm = ref({
    date: "",
    name: "",
    type: "national_holiday",
    applies_to: [],
});

const normalizeTimeForInput = (value) => (value ? String(value).slice(0, 8) : "");
const formatLabel = (value) => String(value || "-").replaceAll("_", " ");
const formatHolidayType = (type) => (type === "collective_leave" ? "Collective Leave" : "National Holiday");
const commaSeparatedToArray = (value) =>
    String(value || "")
        .split(",")
        .map((item) => item.trim())
        .filter(Boolean);

const openPolicyModal = (policy) => {
    selectedPolicy.value = policy;
    policyForm.value = {
        work_start_time: normalizeTimeForInput(policy.work_start_time),
        work_end_time: normalizeTimeForInput(policy.work_end_time),
        work_days_per_week: Number(policy.work_days_per_week || 5),
        default_working_weekdays: Array.isArray(policy.default_working_weekdays)
            ? [...policy.default_working_weekdays]
            : [],
        late_grace_minutes: Number(policy.late_grace_minutes || 0),
        half_day_min_hours: Number(policy.half_day_min_hours || 0),
        warning_absent_pct: Number(policy.warning_absent_pct || 0),
    };
    isPolicyModalOpen.value = true;
};

const closePolicyModal = () => {
    isPolicyModalOpen.value = false;
    selectedPolicy.value = null;
};

const submitPolicyForm = async () => {
    if (!selectedPolicy.value?.id) return;

    isSubmittingPolicy.value = true;
    try {
        const payload = {
            ...policyForm.value,
            work_days_per_week: Number(policyForm.value.work_days_per_week),
            late_grace_minutes: Number(policyForm.value.late_grace_minutes),
            half_day_min_hours: Number(policyForm.value.half_day_min_hours),
            warning_absent_pct: Number(policyForm.value.warning_absent_pct),
        };
        await policyStore.updatePolicy(selectedPolicy.value.id, payload);
        toast.success("Policy updated", "Attendance policy has been updated successfully.");
        closePolicyModal();
    } catch (error) {
        toast.error(
            "Failed to update policy",
            policyStore.error || error?.response?.data?.message || "Failed to save attendance policy.",
        );
    } finally {
        isSubmittingPolicy.value = false;
    }
};

const openEntitlementModal = (entitlement) => {
    selectedEntitlement.value = entitlement;
    entitlementForm.value = {
        is_eligible: Boolean(entitlement.is_eligible),
        is_paid: Boolean(entitlement.is_paid),
        quota_scope: entitlement.quota_scope || "annual",
        quota_days: entitlement.quota_days === null ? null : Number(entitlement.quota_days || 0),
        carry_over_max_days:
            entitlement.carry_over_max_days === null ? null : Number(entitlement.carry_over_max_days || 0),
        requires_attachment: Boolean(entitlement.requires_attachment),
        requires_reason: Boolean(entitlement.requires_reason),
        allowed_mime_types: Array.isArray(entitlement.allowed_mime_types) ? [...entitlement.allowed_mime_types] : [],
        max_attachment_size_kb:
            entitlement.max_attachment_size_kb === null ? null : Number(entitlement.max_attachment_size_kb || 0),
    };
    allowedMimeTypesInput.value = entitlementForm.value.allowed_mime_types.join(", ");
    isEntitlementModalOpen.value = true;
};

const closeEntitlementModal = () => {
    isEntitlementModalOpen.value = false;
    selectedEntitlement.value = null;
    allowedMimeTypesInput.value = "";
};

const submitEntitlementForm = async () => {
    if (!selectedEntitlement.value?.id) return;

    isSubmittingEntitlement.value = true;
    try {
        await entitlementStore.updateEntitlement(selectedEntitlement.value.id, {
            ...entitlementForm.value,
            quota_days:
                entitlementForm.value.quota_days === null || entitlementForm.value.quota_days === ""
                    ? null
                    : Number(entitlementForm.value.quota_days),
            carry_over_max_days:
                entitlementForm.value.carry_over_max_days === null || entitlementForm.value.carry_over_max_days === ""
                    ? null
                    : Number(entitlementForm.value.carry_over_max_days),
            max_attachment_size_kb:
                entitlementForm.value.max_attachment_size_kb === null ||
                entitlementForm.value.max_attachment_size_kb === ""
                    ? null
                    : Number(entitlementForm.value.max_attachment_size_kb),
            allowed_mime_types: commaSeparatedToArray(allowedMimeTypesInput.value),
        });
        toast.success("Entitlement updated", "Leave entitlement rules have been updated successfully.");
        closeEntitlementModal();
    } catch (error) {
        toast.error(
            "Failed to update entitlement",
            entitlementStore.error || error?.response?.data?.message || "Failed to save leave entitlement.",
        );
    } finally {
        isSubmittingEntitlement.value = false;
    }
};

const openHolidayModal = (holiday = null) => {
    selectedHoliday.value = holiday;
    holidayForm.value = {
        date: holiday?.date || "",
        name: holiday?.name || holiday?.description || "",
        type: holiday?.type || "national_holiday",
        applies_to: Array.isArray(holiday?.applies_to) ? [...holiday.applies_to] : [],
    };
    holidayAppliesToInput.value = holidayForm.value.applies_to.join(", ");
    isHolidayModalOpen.value = true;
};

const closeHolidayModal = () => {
    isHolidayModalOpen.value = false;
    selectedHoliday.value = null;
    holidayAppliesToInput.value = "";
};

const submitHolidayForm = async () => {
    isSubmittingHoliday.value = true;
    const payload = {
        ...holidayForm.value,
        applies_to: commaSeparatedToArray(holidayAppliesToInput.value),
    };

    try {
        if (selectedHoliday.value?.id) {
            await holidayStore.updateHoliday(selectedHoliday.value.id, payload);
            toast.success("Holiday updated", "Holiday has been updated successfully.");
        } else {
            await holidayStore.createHoliday(payload);
            toast.success("Holiday created", "Holiday has been added successfully.");
        }
        closeHolidayModal();
        await holidayStore.fetchAllPaginated({
            page: holidayStore.meta.current_page || 1,
            row_per_page: holidayStore.meta.per_page || 10,
        });
    } catch (error) {
        toast.error(
            "Failed to save holiday",
            holidayStore.error || error?.response?.data?.message || "Failed to save holiday.",
        );
    } finally {
        isSubmittingHoliday.value = false;
    }
};

onMounted(async () => {
    try {
        await Promise.all([
            holidayStore.fetchAllPaginated(),
            policyStore.fetchPolicies(),
            entitlementStore.fetchEntitlements(),
        ]);
    } catch (error) {
        toast.error(
            "Failed to load attendance settings",
            policyStore.error ||
                entitlementStore.error ||
                holidayStore.error ||
                error?.response?.data?.message ||
                "Failed to load settings data.",
        );
    }
});
</script>

<style scoped>
.fade-enter-active,
.fade-leave-active {
    transition:
        opacity 0.4s ease,
        transform 0.4s ease;
}

.fade-enter-from,
.fade-leave-to {
    opacity: 0;
    transform: translateY(10px);
}
</style>
