<script setup>
import { computed, onMounted } from "vue";
import { storeToRefs } from "pinia";
import { Clock3Icon } from "lucide-vue-next";
import { can, canOneOf } from "@/helpers/permissionHelper";
import { useAttendanceStore } from "@/stores/attendance";
import { useAuthStore } from "@/stores/auth";
import { useToast } from "@/composables/useToast";
import { RouterLink } from "vue-router";

const attendanceStore = useAttendanceStore();
const { todayAttendance, loading } = storeToRefs(attendanceStore);
const toast = useToast();
const isCheckedIn = computed(() => todayAttendance.value?.check_in && !todayAttendance.value?.check_out);
const isRemote = computed(() => useAuthStore().user?.employee_profile?.job_information?.work_location === "remote");
const canClock = computed(
    () => !isRemote.value && can(isCheckedIn.value ? "attendance-check-out" : "attendance-check-in"),
);
const canRequestLeave = computed(
    () =>
        can("leave-request-create") &&
        canOneOf(["attendance-my-attendances", "attendance-check-in", "attendance-check-out"]),
);
const clockLabel = computed(() => (isCheckedIn.value ? "Clock Out" : "Clock In"));
const clockDisabled = computed(() => {
    if (loading.value) return true;
    if (!isCheckedIn.value) return false;
    if (!todayAttendance.value?.check_in) return true;

    return Date.now() - new Date(todayAttendance.value.check_in).getTime() < 8 * 60 * 60 * 1000;
});

const handleClock = async () => {
    try {
        if (isCheckedIn.value) {
            await attendanceStore.checkOut({ check_out_lat: null, check_out_long: null });
            toast.success("Clocked Out", "You have successfully clocked out.");
        } else {
            await attendanceStore.checkIn({ check_in_lat: null, check_in_long: null });
            toast.success("Clocked In", "You have successfully clocked in.");
        }
        await attendanceStore.fetchTodayAttendance();
    } catch (error) {
        toast.error("Action Failed", error?.response?.data?.message || "Failed to process attendance action.");
    }
};

onMounted(() => {
    if (canOneOf(["attendance-check-in", "attendance-check-out"])) {
        attendanceStore.fetchTodayAttendance();
    }
});
</script>

<template>
    <div
        v-if="canClock || canRequestLeave"
        class="mt-4 rounded-2xl border border-brand-border bg-[var(--color-surface)] p-4 sm:p-5"
    >
        <h3 class="text-brand-dark text-lg font-bold mb-3">Your attendance and leave</h3>
        <div class="flex flex-wrap gap-3">
            <button
                v-if="canClock"
                type="button"
                data-action-id="clock-in-out"
                :disabled="clockDisabled"
                class="inline-flex min-h-11 items-center gap-2 rounded-xl bg-brand-primary px-4 py-3 text-sm font-semibold text-white hover:brightness-110 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-primary disabled:cursor-not-allowed disabled:opacity-50"
                @click="handleClock"
            >
                <Clock3Icon class="h-4 w-4" aria-hidden="true" />
                {{ clockLabel }}
            </button>
            <RouterLink
                v-if="canRequestLeave"
                data-action-id="request-leave"
                :to="{ name: 'staffMember.attendance.my-attendances', query: { action: 'request-leave' } }"
                class="inline-flex min-h-11 items-center rounded-xl border border-brand-border px-4 py-3 text-sm font-semibold text-brand-dark hover:bg-[var(--color-surface-overlay)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-primary"
            >
                Request leave
            </RouterLink>
        </div>
    </div>
</template>
