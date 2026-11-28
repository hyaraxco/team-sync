<script setup>
import { ref, onMounted, computed } from "vue";
import { storeToRefs } from "pinia";
import { usePerformanceGoalStore } from "@/stores/performanceGoal";
import { useRouter } from "vue-router";
import { Target, TrendingUp, Calendar, CheckCircle2, Clock, AlertTriangle, XCircle, Plus } from "lucide-vue-next";
import { can } from "@/helpers/permissionHelper";
import { useToast } from "@/composables/useToast";
import MainCard from "@/components/common/MainCard.vue";
import EmptyState from "@/components/common/EmptyState.vue";
import StatusBadge from "@/components/common/StatusBadge.vue";
import ModalWrapper from "@/components/common/ModalWrapper.vue";
import Alert from "@/components/common/Alert.vue";

const router = useRouter();
const performanceGoalStore = usePerformanceGoalStore();
const toast = useToast();
const { teamGoals, goalsLoading, assignees, assigneesLoading, assigneesError } = storeToRefs(performanceGoalStore);
const canAssignTeamGoal = computed(() => can("goal-assign-team"));

const showAssignModal = ref(false);
const assignSubmitting = ref(false);
const assignFormError = ref("");
const defaultAssignForm = () => ({
    staff_member_id: "",
    title: "",
    description: "",
    goal_type: "okr",
    category: "",
    start_date: "",
    due_date: "",
    target_value: "",
    unit: "",
});
const assignForm = ref(defaultAssignForm());

const loadAssignees = async () => {
    try {
        await performanceGoalStore.fetchTeamGoalAssignees();
    } catch {
        // assigneesError tracked in store
    }
};

const openAssignModal = async () => {
    assignForm.value = defaultAssignForm();
    assignFormError.value = "";
    showAssignModal.value = true;
    await loadAssignees();
};

const closeAssignModal = () => {
    showAssignModal.value = false;
    assignFormError.value = "";
};

const assigneeLabel = (member) => {
    const name = member.name || member.user?.name || member.full_name || member.code || "Employee";
    return member.job_title ? `${name} — ${member.job_title}` : name;
};

const submitTeamGoal = async () => {
    if (!assignForm.value.staff_member_id || !assignForm.value.title.trim() || assignSubmitting.value) {
        return;
    }
    assignSubmitting.value = true;
    assignFormError.value = "";
    try {
        await performanceGoalStore.createGoal({
            ...assignForm.value,
            staff_member_id: Number(assignForm.value.staff_member_id),
            target_value: assignForm.value.target_value === "" ? null : String(assignForm.value.target_value),
        });
        toast.success("Team goal assigned", "The goal has been assigned successfully.");
        closeAssignModal();
        await performanceGoalStore.fetchTeamGoals();
    } catch (error) {
        assignFormError.value =
            performanceGoalStore.error || error?.response?.data?.message || "Failed to assign team goal.";
        toast.error("Failed to assign goal", assignFormError.value);
    } finally {
        assignSubmitting.value = false;
    }
};

const selectedStatus = ref("all");

const filteredGoals = computed(() => {
    let goals = teamGoals.value;

    if (selectedStatus.value !== "all") {
        goals = goals.filter((goal) => goal.status === selectedStatus.value);
    }

    return goals;
});

const goalTypes = [
    { value: "okr", label: "OKR", color: "bg-[var(--color-surface-raised)] text-brand-dark" },
    { value: "kpi", label: "KPI", color: "bg-[var(--color-surface-raised)] text-brand-dark" },
    {
        value: "development",
        label: "Development",
        color: "bg-[var(--color-surface-raised)] text-brand-dark",
    },
    {
        value: "project",
        label: "Project",
        color: "bg-[var(--color-surface-raised)] text-brand-dark",
    },
];

const statusConfig = {
    not_started: { label: "Not Started", color: "secondary", icon: Clock },
    in_progress: { label: "In Progress", color: "info", icon: TrendingUp },
    at_risk: { label: "At Risk", color: "warning", icon: AlertTriangle },
    completed: { label: "Completed", color: "success", icon: CheckCircle2 },
    cancelled: { label: "Cancelled", color: "danger", icon: XCircle },
};

const getTypeColor = (type) => {
    return goalTypes.find((goalType) => goalType.value === type)?.color || "bg-gray-100 text-gray-700";
};

const getProgressColor = (percentage) => {
    if (percentage >= 80) return "bg-green-500";
    if (percentage >= 50) return "bg-blue-500";
    if (percentage >= 25) return "bg-yellow-500";
    return "bg-red-500";
};

const getDaysRemaining = (dueDate) => {
    const today = new Date();
    const due = new Date(dueDate);
    const diffTime = due - today;
    const diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24));
    return diffDays;
};

const getAssigneeName = (goal) => {
    return goal?.assignee?.full_name || goal?.staff_member?.full_name || goal?.staff_member_name || "Unassigned";
};

const viewGoal = (goalId) => {
    router.push({
        name: "admin.performance.goal.detail",
        params: { id: goalId },
    });
};

onMounted(async () => {
    await performanceGoalStore.fetchTeamGoals();
});
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <h1 class="text-3xl font-bold text-brand-dark">Team Goals</h1>
                <p class="text-brand-light mt-1">Monitor and manage your team's goals</p>
            </div>
            <button
                v-if="canAssignTeamGoal"
                type="button"
                class="inline-flex items-center gap-2 px-4 py-2 bg-primary-700 text-white rounded-lg hover:bg-primary-800 transition-colors font-semibold text-sm cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                @click="openAssignModal"
            >
                <Plus class="w-4 h-4" />
                Assign Goal
            </button>
        </div>

        <div class="bg-[var(--color-surface)] border border-brand-border rounded-2xl p-4 sm:p-6 space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pb-4 border-b border-brand-border">
                <div class="w-full sm:w-64">
                    <label class="block text-xs font-semibold text-brand-light uppercase tracking-wide mb-1.5">Status</label>
                    <select
                        v-model="selectedStatus"
                        aria-label="Filter by status"
                        class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus:ring-2 focus:ring-brand-primary"
                    >
                        <option value="all">All Statuses</option>
                        <option value="not_started">Not Started</option>
                        <option value="in_progress">In Progress</option>
                        <option value="completed">Completed</option>
                        <option value="at_risk">At Risk</option>
                    </select>
                </div>
            </div>

            <div v-if="goalsLoading" role="status" class="flex justify-center items-center py-12">
                <div class="animate-spin rounded-full h-8 w-8 border-b-2 border-brand-primary"></div>
                <span class="sr-only">Loading team goals...</span>
            </div>

        <div v-else-if="filteredGoals.length > 0" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            <MainCard
                v-for="goal in filteredGoals"
                :key="goal.id"
                class="hover:ring-2 hover:ring-brand-primary/20 transition-all duration-200 group relative overflow-hidden"
            >
                <div class="absolute top-4 right-4">
                    <span class="px-3 py-1 rounded-full text-xs font-semibold" :class="getTypeColor(goal.goal_type)">
                        {{ goalTypes.find((goalType) => goalType.value === goal.goal_type)?.label }}
                    </span>
                </div>

                <div class="space-y-4">
                    <div>
                        <div class="flex items-start gap-3 mb-2">
                            <Target class="w-6 h-6 text-brand-primary flex-shrink-0 mt-1" />
                            <div>
                                <h3 class="text-lg font-semibold text-brand-dark group-hover:text-brand-primary transition-colors">
                                    <button
                                        type="button"
                                        class="text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary rounded cursor-pointer"
                                        @click.stop="viewGoal(goal.id)"
                                    >
                                        {{ goal.title }}
                                    </button>
                                </h3>
                                <p class="text-xs text-brand-light mt-1">
                                    {{ getAssigneeName(goal) }}
                                </p>
                            </div>
                        </div>
                        <p class="text-sm text-brand-light line-clamp-2">
                            {{ goal.description || "Deskripsi belum tersedia" }}
                        </p>
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-xs font-medium text-brand-light">Progress</span>
                            <span class="text-sm font-bold text-brand-dark">{{ goal.completion_percentage }}%</span>
                        </div>
                        <div class="w-full bg-[var(--color-surface-overlay)] border border-brand-border rounded-full h-2 overflow-hidden">
                            <div
                                class="h-full rounded-full transition-all duration-300"
                                :class="getProgressColor(goal.completion_percentage)"
                                :style="{ width: `${goal.completion_percentage}%` }"
                            ></div>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3 pt-3 border-t border-brand-border">
                        <div>
                            <p class="text-xs text-brand-light uppercase tracking-wide">Due Date</p>
                            <p class="text-sm font-medium text-brand-dark mt-1">
                                {{ goal.due_date ? new Date(goal.due_date).toLocaleDateString() : "-" }}
                            </p>
                        </div>
                        <div>
                            <p class="text-xs text-brand-light uppercase tracking-wide">Category</p>
                            <p class="text-sm font-medium text-brand-dark mt-1">
                                {{ goal.category || "-" }}
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center justify-between pt-3 border-t border-brand-border">
                        <div class="flex items-center gap-2">
                            <Calendar class="w-4 h-4 text-brand-light" />
                            <span class="text-xs text-brand-light">
                                Due {{ new Date(goal.due_date).toLocaleDateString() }}
                            </span>
                            <span
                                v-if="getDaysRemaining(goal.due_date) < 7 && goal.status !== 'completed'"
                                class="text-xs font-semibold text-red-600"
                            >
                                ({{ getDaysRemaining(goal.due_date) }} days left)
                            </span>
                        </div>
                        <StatusBadge :value="goal.status" :label="statusConfig[goal.status]?.label" />
                    </div>
                </div>
            </MainCard>
        </div>

        <div v-else class="py-12">
            <EmptyState
                icon="Target"
                title="Sasaran tim belum tersedia"
                subtitle="Sesuaikan filter atau minta anggota tim membuat sasaran."
                size="lg"
            />
        </div>
    </div>
        <ModalWrapper :show="showAssignModal" title="Assign Team Goal" maxWidth="2xl" @close="closeAssignModal">
            <div v-if="assigneesLoading" role="status" class="flex justify-center items-center py-8">
                <div class="animate-spin rounded-full h-8 w-8 border-b-2 border-brand-primary"></div>
                <span class="sr-only">Loading assignable team members...</span>
            </div>

            <div v-else-if="assigneesError" class="space-y-4">
                <Alert type="danger" title="Unable to load team members" :message="assigneesError" :show="true" />
                <button type="button" class="btn-secondary cursor-pointer" @click="loadAssignees">Retry</button>
            </div>

            <EmptyState
                v-else-if="!assignees.length"
                icon="Users"
                title="No team members available"
                subtitle="No eligible team members are available for goal assignment."
            />

            <form v-else id="assign-team-goal-form" class="space-y-4" @submit.prevent="submitTeamGoal">
                <Alert
                    v-if="assignFormError"
                    type="danger"
                    title="Unable to assign goal"
                    :message="assignFormError"
                    :show="Boolean(assignFormError)"
                />

                <div>
                    <label for="team_goal_assignee" class="block text-sm font-medium text-brand-dark mb-1.5">Team Member *</label>
                    <select
                        id="team_goal_assignee"
                        v-model="assignForm.staff_member_id"
                        name="staff_member_id"
                        required
                        class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary cursor-pointer"
                    >
                        <option value="">Select a team member</option>
                        <option v-for="member in assignees" :key="member.id" :value="String(member.id)">
                            {{ assigneeLabel(member) }}
                        </option>
                    </select>
                </div>

                <div>
                    <label for="team_goal_title" class="block text-sm font-medium text-brand-dark mb-1.5">Title *</label>
                    <input
                        id="team_goal_title"
                        v-model="assignForm.title"
                        name="title"
                        type="text"
                        required
                        class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                    />
                </div>

                <div>
                    <label for="team_goal_description" class="block text-sm font-medium text-brand-dark mb-1.5">Description</label>
                    <textarea
                        id="team_goal_description"
                        v-model="assignForm.description"
                        name="description"
                        rows="3"
                        class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                    ></textarea>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="team_goal_type" class="block text-sm font-medium text-brand-dark mb-1.5">Goal Type *</label>
                        <select
                            id="team_goal_type"
                            v-model="assignForm.goal_type"
                            name="goal_type"
                            required
                            class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary cursor-pointer"
                        >
                            <option value="okr">OKR</option>
                            <option value="kpi">KPI</option>
                            <option value="development">Development</option>
                            <option value="project">Project</option>
                        </select>
                    </div>
                    <div>
                        <label for="team_goal_category" class="block text-sm font-medium text-brand-dark mb-1.5">Category</label>
                        <input
                            id="team_goal_category"
                            v-model="assignForm.category"
                            name="category"
                            type="text"
                            class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                        />
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="team_goal_start_date" class="block text-sm font-medium text-brand-dark mb-1.5">Start Date *</label>
                        <input
                            id="team_goal_start_date"
                            v-model="assignForm.start_date"
                            name="start_date"
                            type="date"
                            required
                            class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                        />
                    </div>
                    <div>
                        <label for="team_goal_due_date" class="block text-sm font-medium text-brand-dark mb-1.5">Due Date *</label>
                        <input
                            id="team_goal_due_date"
                            v-model="assignForm.due_date"
                            name="due_date"
                            type="date"
                            required
                            class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                        />
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="team_goal_target_value" class="block text-sm font-medium text-brand-dark mb-1.5">Target Value</label>
                        <input
                            id="team_goal_target_value"
                            v-model="assignForm.target_value"
                            name="target_value"
                            type="number"
                            step="0.01"
                            min="0"
                            class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                        />
                    </div>
                    <div>
                        <label for="team_goal_unit" class="block text-sm font-medium text-brand-dark mb-1.5">Unit</label>
                        <input
                            id="team_goal_unit"
                            v-model="assignForm.unit"
                            name="unit"
                            type="text"
                            placeholder="hours, %, tasks"
                            class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                        />
                    </div>
                </div>

                <div class="flex justify-end gap-3 pt-4 border-t border-brand-border">
                    <button
                        type="button"
                        class="px-4 py-2 border border-brand-border rounded-lg text-brand-dark hover:bg-[var(--color-surface-overlay)] text-sm font-semibold cursor-pointer"
                        @click="closeAssignModal"
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        :disabled="assignSubmitting"
                        class="px-4 py-2 bg-primary-700 text-white rounded-lg hover:bg-primary-800 text-sm font-semibold disabled:opacity-50 cursor-pointer"
                    >
                        {{ assignSubmitting ? "Assigning..." : "Assign Goal" }}
                    </button>
                </div>
            </form>
        </ModalWrapper>
    </div>
</template>
