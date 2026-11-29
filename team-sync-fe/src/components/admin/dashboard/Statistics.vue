<script setup>
import { onMounted, computed } from "vue";
import { RouterLink } from "vue-router";
import { can } from "@/helpers/permissionHelper";
import StatsCard from "@/components/common/StatsCard.vue";
import { useDashboardStore } from "@/stores/dashboard";

const dashboardStore = useDashboardStore();

onMounted(() => {
    dashboardStore.fetchStatistics();
});

const employees = computed(
    () =>
        dashboardStore.statistics?.staffMembers ??
        dashboardStore.statistics?.employees ?? { total: 0, active: 0, new_hires: 0 },
);
const teams = computed(() => dashboardStore.statistics?.teams ?? { total: 0, new_teams: 0 });
const attendance = computed(() => dashboardStore.statistics?.attendance ?? { rate: 0, change: 0 });
const performance = computed(
    () => dashboardStore.statistics?.performance ?? { promotion_eligible: 0, pip_required: 0 },
);
const loading = computed(() => dashboardStore.loading);
</script>

<template>
    <div class="mb-6">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 sm:gap-4">
            <StatsCard
                title="PIP Required"
                :value="performance.pip_required"
                subtitle="Need improvement plan"
                :subtitleColor="performance.pip_required > 0 ? 'text-danger' : 'text-success'"
                iconName="AlertTriangleIcon"
                :loading="loading"
            />
            <StatsCard
                title="Promotion Eligible"
                :value="performance.promotion_eligible"
                subtitle="From completed reviews"
                subtitleColor="text-brand-light"
                iconName="TrendingUpIcon"
                :loading="loading"
            />
            <StatsCard
                title="Attendance Rate"
                :value="`${attendance.rate}%`"
                :subtitle="`${attendance.change >= 0 ? '+' : ''}${attendance.change}% from last week`"
                :subtitleColor="attendance.change >= 0 ? 'text-success' : 'text-danger'"
                iconName="CalendarCheckIcon"
                :loading="loading"
            />
            <StatsCard
                title="Our Employees"
                :value="employees.total.toLocaleString()"
                :subtitle="`+${employees.added_this_month} this month`"
                subtitleColor="text-brand-light"
                iconName="UsersIcon"
                :loading="loading"
            />
            <StatsCard
                title="Total Teams"
                :value="teams.total"
                :subtitle="`+${teams.new_teams} new teams`"
                subtitleColor="text-success"
                iconName="UsersIcon"
                :loading="loading"
            />
        </div>
        <div
            v-if="can('review-cycle-manage')"
            class="mt-4 rounded-2xl border border-brand-border bg-[var(--color-surface)] p-4 sm:p-5"
        >
            <h3 class="text-brand-dark text-lg font-bold mb-3">Performance follow-up</h3>
            <RouterLink
                v-if="can('review-cycle-manage')"
                :to="{ name: 'admin.performance.cycles' }"
                class="inline-flex min-h-11 items-center rounded-xl bg-brand-primary px-4 py-3 text-sm font-semibold text-white hover:brightness-110 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-primary"
            >
                Review performance cycles
            </RouterLink>
        </div>
    </div>
</template>
