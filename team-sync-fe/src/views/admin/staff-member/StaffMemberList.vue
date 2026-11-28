<script setup>
import Statistics from "@/components/admin/staff-member/list/Statistics.vue";
import CardList from "@/components/admin/staff-member/list/CardList.vue";
import SearchFilter from "@/components/common/SearchFilter.vue";
import { useStaffMemberStore } from "@/stores/staffMember";
import { useOptionStore } from "@/stores/option";
import { storeToRefs } from "pinia";
import { onMounted } from "vue";
import { UserPlus } from "lucide-vue-next";
import Pagination from "@/components/admin/team/Pagination.vue";
import { can } from "@/helpers/permissionHelper";
import Alert from "@/components/common/Alert.vue";
import EmptyState from "@/components/common/EmptyState.vue";
import { useSearchFilter } from "@/composables/useSearchFilter";

const staffMemberStore = useStaffMemberStore();
const { staffMembers: employees, meta, loading, error, success } = storeToRefs(staffMemberStore);

const optionStore = useOptionStore();
const { employmentTypes, jobStatuses } = storeToRefs(optionStore);
const { fetchEmploymentTypes, fetchJobStatuses } = optionStore;

const { filters, fetchData, handleSearch, handleReset, handlePageChange, handlePerPageChange } = useSearchFilter({
    defaultFilters: { search: null, type: "", status: "" },
    fetchFn: staffMemberStore.fetchStaffMembersPaginated,
});

onMounted(async () => {
    await fetchData();
    await fetchEmploymentTypes();
    await fetchJobStatuses();
});
</script>

<template>
    <Statistics />

    <!-- Search Section -->
    <div class="mb-6">
        <SearchFilter
            placeholder="Search employees by name, department, role..."
            :filters="[
                {
                    key: 'type',
                    label: 'All Types',
                    icon: 'Briefcase',
                    options: employmentTypes,
                },
                {
                    key: 'status',
                    label: 'All Status',
                    icon: 'CheckCircle',
                    options: jobStatuses,
                },
            ]"
            @search="handleSearch"
            @reset="handleReset"
        />
    </div>

    <Alert type="success" :title="success || ''" :message="success || ''" :show="Boolean(success)" />

    <div class="bg-[var(--color-surface)] border border-brand-border rounded-2xl mb-6 p-4 sm:p-5">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-6">
            <div>
                <h3 class="text-brand-dark font-['Plus_Jakarta_Sans'] text-[20px] font-bold">All Staff Members</h3>
                <p class="text-brand-light font-['Plus_Jakarta_Sans'] text-[14px] font-normal mt-1">
                    Showing {{ meta.from }} - {{ meta.to }} of {{ meta.total }} employees
                </p>
            </div>
            <div class="flex flex-col sm:flex-row sm:items-center gap-2 w-full sm:w-auto">
                <RouterLink
                    v-if="can('staff-member-create')"
                    :to="{ name: 'admin.staffMembers.create' }"
                    class="btn-primary rounded-lg hover:brightness-110 focus:ring-2 focus:ring-brand-primary transition-all duration-300 bg-brand-primary px-4 py-3 flex items-center justify-center gap-2 w-full sm:w-auto"
                >
                    <UserPlus class="w-4 h-4 text-white" />
                    <span class="text-brand-white text-sm font-semibold">Add Staff Member</span>
                </RouterLink>
            </div>
        </div>

        <!-- Employee Grid -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4 mb-6">
            <div v-if="loading" class="col-span-full py-8 text-center text-brand-light" role="status">
                Loading staff members…
            </div>
            <div v-else-if="error" class="col-span-full">
                <Alert type="danger" title="Unable to load staff members" :message="error" :show="true" />
                <button type="button" class="btn-secondary" @click="fetchData">Retry</button>
            </div>
            <EmptyState
                v-else-if="employees.length === 0"
                icon="Users"
                title="No staff members found"
                subtitle="Try adjusting your search or filters."
            />
            <CardList v-else v-for="employee in employees" :key="employee.id" :data="employee" />
        </div>
        <!-- Pagination -->
        <Pagination
            :meta="meta"
            :loading="loading"
            @page-change="handlePageChange"
            @per-page-change="handlePerPageChange"
        />
    </div>
</template>
