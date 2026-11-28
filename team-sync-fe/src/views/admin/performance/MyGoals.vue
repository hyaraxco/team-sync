<script setup>
import { ref, onMounted, computed } from "vue";
import { storeToRefs } from "pinia";
import { usePerformanceGoalStore } from "@/stores/performanceGoal";
import { useAuthStore } from "@/stores/auth";
import { useRouter } from "vue-router";
import { useToast } from "@/composables/useToast";
import { useConfirmAction } from "@/composables/useConfirmAction";
import { can } from "@/helpers/permissionHelper";
import {
    Target,
    TrendingUp,
    Calendar,
    Plus,
    CheckCircle2,
    Clock,
    AlertTriangle,
    XCircle,
    X,
    MoreVertical,
    Pencil,
    Trash2,
} from "lucide-vue-next";
import MainCard from "@/components/common/MainCard.vue";
import EmptyState from "@/components/common/EmptyState.vue";
import StatusBadge from "@/components/common/StatusBadge.vue";

const router = useRouter();
const goalStore = usePerformanceGoalStore();
const authStore = useAuthStore();
const { myGoals, goalsLoading } = storeToRefs(goalStore);
const toast = useToast();

const selectedType = ref("all");
const selectedStatus = ref("all");

const hasActiveFilters = computed(() => {
    return selectedType.value !== "all" || selectedStatus.value !== "all";
});

const clearFilters = () => {
    selectedType.value = "all";
    selectedStatus.value = "all";
};
const showCreateModal = ref(false);
const createLoading = ref(false);
const editingGoalId = ref(null);
const openActionMenuId = ref(null);

const defaultCreateForm = () => ({
    title: "",
    description: "",
    goal_type: "okr",
    category: "",
    start_date: "",
    due_date: "",
    target_value: "",
    unit: "",
});

const createForm = ref(defaultCreateForm());

const canCreateGoal = computed(() => can("goal-create-own"));
const currentEmployeeId = computed(
    () => authStore.user?.employee_profile?.id || authStore.user?.employeeProfile?.id || null,
);
const isEditMode = computed(() => editingGoalId.value !== null);

const { openModal, closeModal, confirmAction, error: confirmActionError } = useConfirmAction();

const filteredGoals = computed(() => {
    let goals = myGoals.value;
    if (selectedType.value !== "all") {
        goals = goals.filter((g) => g.goal_type === selectedType.value);
    }
    if (selectedStatus.value !== "all") {
        goals = goals.filter((g) => g.status === selectedStatus.value);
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
    return goalTypes.find((t) => t.value === type)?.color || "bg-gray-100 text-gray-700";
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

const viewGoal = (goalId) => {
    router.push({
        name: "admin.performance.goal.detail",
        params: { id: goalId },
    });
};

const toDateInputValue = (value) => {
    if (!value) {
        return "";
    }

    const parsedDate = new Date(value);

    if (Number.isNaN(parsedDate.getTime())) {
        return "";
    }

    return parsedDate.toISOString().split("T")[0];
};

const canManageGoal = (goal) => {
    if (!goal || !currentEmployeeId.value) {
        return false;
    }

    if (goal.staff_member_id !== currentEmployeeId.value) {
        return false;
    }

    return !["completed", "cancelled"].includes(goal.status);
};

const createGoal = () => {
    editingGoalId.value = null;
    createForm.value = defaultCreateForm();
    showCreateModal.value = true;
};

const editGoal = (goal) => {
    if (!canManageGoal(goal)) {
        return;
    }

    editingGoalId.value = goal.id;
    createForm.value = {
        title: goal.title || "",
        description: goal.description || "",
        goal_type: goal.goal_type || "okr",
        category: goal.category || "",
        start_date: toDateInputValue(goal.start_date),
        due_date: toDateInputValue(goal.due_date),
        target_value: goal.target_value ?? "",
        unit: goal.unit || "",
    };
    openActionMenuId.value = null;
    showCreateModal.value = true;
};

const toggleActionMenu = (goalId) => {
    openActionMenuId.value = openActionMenuId.value === goalId ? null : goalId;
};

const closeCreateModal = () => {
    showCreateModal.value = false;
    editingGoalId.value = null;
    createForm.value = defaultCreateForm();
};

const deleteGoal = async (goal) => {
    if (!canManageGoal(goal)) {
        return;
    }

    openModal(goal);

    try {
        await confirmAction(async (selectedGoal) => {
            await goalStore.deleteGoal(selectedGoal.id);
        });

        if (confirmActionError.value) {
            throw confirmActionError.value;
        }

        toast.success("Goal deleted successfully");
    } catch (error) {
        toast.error("Failed to delete goal", error?.response?.data?.message || error?.message || "Please try again");
    } finally {
        openActionMenuId.value = null;
    }
};

const submitGoal = async () => {
    if (!createForm.value.title || !createForm.value.goal_type) {
        toast.warning("Title and goal type are required");
        return;
    }

    createLoading.value = true;

    try {
        const payload = {
            ...createForm.value,
            staff_member_id: currentEmployeeId.value,
            target_value: createForm.value.target_value === "" ? null : Number(createForm.value.target_value),
        };

        if (isEditMode.value) {
            await goalStore.updateGoal(editingGoalId.value, payload);
            toast.success("Goal updated successfully");
        } else {
            await goalStore.createGoal(payload);
            await goalStore.fetchMyGoals();
            toast.success("Goal created successfully");
        }

        closeCreateModal();
    } catch (error) {
        toast.error(
            isEditMode.value ? "Failed to update goal" : "Failed to create goal",
            error?.response?.data?.message || error?.message || "Please try again",
        );
    } finally {
        createLoading.value = false;
    }
};

onMounted(async () => {
    await goalStore.fetchMyGoals();
});
</script>

<template>
    <div class="space-y-6">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-3xl font-bold text-brand-dark">My Goals</h1>
                <p class="text-brand-light mt-1">Track your objectives and key results</p>
            </div>
            <button
                v-if="canCreateGoal"
                class="flex items-center gap-2 px-4 py-2 bg-primary-700 text-white rounded-lg hover:bg-primary-800 transition-colors font-semibold text-sm"
                @click="createGoal"
            >
                <Plus class="w-5 h-5" />
                Create Goal
            </button>
        </div>

        <div class="bg-[var(--color-surface)] border border-brand-border rounded-2xl p-4 sm:p-6 space-y-6">
            <div class="flex flex-wrap items-end gap-4 pb-4 border-b border-brand-border">
                <div class="flex-1 min-w-[200px]">
                    <label class="block text-xs font-semibold text-brand-light uppercase tracking-wide mb-1.5">Goal Type</label>
                    <select
                        v-model="selectedType"
                        aria-label="Filter by goal type"
                        class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus:ring-2 focus:ring-brand-primary"
                    >
                        <option value="all">All Types</option>
                        <option v-for="type in goalTypes" :key="type.value" :value="type.value">
                            {{ type.label }}
                        </option>
                    </select>
                </div>
                <div class="flex-1 min-w-[200px]">
                    <label class="block text-xs font-semibold text-brand-light uppercase tracking-wide mb-1.5">Status</label>
                    <select
                        v-model="selectedStatus"
                        aria-label="Filter by status"
                        class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus:ring-2 focus:ring-brand-primary"
                    >
                        <option value="all">All Statuses</option>
                        <option value="not_started">Not Started</option>
                        <option value="in_progress">In Progress</option>
                        <option value="at_risk">At Risk</option>
                        <option value="completed">Completed</option>
                    </select>
                </div>
                <button
                    v-if="hasActiveFilters"
                    @click="clearFilters"
                    class="px-4 py-2.5 rounded-xl border border-brand-border text-sm font-semibold text-brand-dark hover:bg-[var(--color-surface-overlay)] transition-colors flex items-center gap-2"
                >
                    <X class="w-4 h-4 text-brand-light" />
                    Clear filters
                </button>
            </div>

            <div v-if="goalsLoading" role="status" class="flex justify-center items-center py-12">
                <div class="animate-spin rounded-full h-8 w-8 border-b-2 border-brand-primary"></div>
                <span class="sr-only">Loading goals...</span>
            </div>

        <div v-else-if="filteredGoals.length > 0" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            <MainCard
                v-for="goal in filteredGoals"
                :key="goal.id"
                class="hover:ring-2 hover:ring-brand-primary/20 transition-all duration-200 group relative overflow-hidden"
            >
                <div class="absolute top-4 right-4">
                    <div class="flex items-center gap-2">
                        <span
                            class="px-3 py-1 rounded-full text-xs font-semibold"
                            :class="getTypeColor(goal.goal_type)"
                        >
                            {{ goalTypes.find((t) => t.value === goal.goal_type)?.label }}
                        </span>

                        <div v-if="canManageGoal(goal)" class="relative">
                            <button
                                type="button"
                                class="p-1.5 rounded-md hover:bg-[var(--color-surface-overlay)] transition-colors cursor-pointer"
                                title="Actions"
                                aria-label="Goal actions"
                                aria-haspopup="menu"
                                :aria-expanded="openActionMenuId === goal.id"
                                @click.stop="toggleActionMenu(goal.id)"
                                @keydown.escape="openActionMenuId = null"
                            >
                                <MoreVertical class="w-4 h-4 text-brand-light" />
                            </button>

                            <div
                                v-if="openActionMenuId === goal.id"
                                role="menu"
                                class="absolute right-0 mt-2 w-36 bg-[var(--color-surface)] border border-brand-border rounded-lg shadow-lg py-1 z-10"
                                @click.stop
                                @keydown.escape="openActionMenuId = null"
                            >
                                <button
                                    class="w-full px-3 py-2 text-sm text-left text-brand-dark hover:bg-[var(--color-surface-raised)] flex items-center gap-2"
                                    @click.stop="editGoal(goal)"
                                >
                                    <Pencil class="w-4 h-4" />
                                    Edit
                                </button>
                                <button
                                    class="w-full px-3 py-2 text-sm text-left text-red-600 hover:bg-red-50 flex items-center gap-2"
                                    @click.stop="deleteGoal(goal)"
                                >
                                    <Trash2 class="w-4 h-4" />
                                    Delete
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="space-y-4">
                    <div>
                        <div class="flex items-start gap-3 mb-2">
                            <Target class="w-6 h-6 text-brand-primary flex-shrink-0 mt-1" />
                            <h3 class="text-lg font-semibold text-brand-dark group-hover:text-brand-primary transition-colors">
                                <button
                                    type="button"
                                    class="text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary rounded cursor-pointer"
                                    @click.stop="viewGoal(goal.id)"
                                >
                                    {{ goal.title }}
                                </button>
                            </h3>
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
                            <p class="text-xs text-brand-light uppercase tracking-wide">Target</p>
                            <p class="text-sm font-medium text-brand-dark mt-1">
                                {{ goal.target_value || "-" }} {{ goal.unit || "" }}
                            </p>
                        </div>
                        <div>
                            <p class="text-xs text-brand-light uppercase tracking-wide">Current</p>
                            <p class="text-sm font-medium text-brand-dark mt-1">
                                {{ goal.current_value || "-" }} {{ goal.unit || "" }}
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
                    title="Belum ada sasaran"
                    subtitle="Tetapkan sasaran untuk melacak progres dan pencapaian Anda."
                    size="lg"
                >
                    <button
                        v-if="canCreateGoal"
                        class="mt-4 inline-flex items-center gap-2 px-6 py-3 bg-primary-700 text-white rounded-lg hover:bg-primary-800 transition-colors font-semibold text-sm"
                        @click="createGoal"
                    >
                        <Plus class="w-5 h-5" />
                        Buat Sasaran Pertama
                    </button>
                </EmptyState>
            </div>
        </div>
        <div v-if="showCreateModal" class="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4">
            <MainCard class="w-full max-w-2xl max-h-[90vh] overflow-y-auto">
                <div class="flex items-center justify-between mb-6">
                    <h2 class="text-xl font-bold text-brand-dark">
                        {{ isEditMode ? "Edit Goal" : "Create Goal" }}
                    </h2>
                    <button class="p-2 rounded-lg hover:bg-gray-100 transition-colors" @click="closeCreateModal">
                        <X class="w-5 h-5 text-brand-light" />
                    </button>
                </div>

                <form class="space-y-4" @submit.prevent="submitGoal">
                    <div>
                        <label class="block text-sm font-medium text-brand-dark mb-2">Title</label>
                        <input
                            v-model="createForm.title"
                            type="text"
                            required
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-primary focus:border-transparent"
                        />
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-brand-dark mb-2">Description</label>
                        <textarea
                            v-model="createForm.description"
                            rows="3"
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-primary focus:border-transparent"
                        ></textarea>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-brand-dark mb-2">Goal Type</label>
                            <select
                                v-model="createForm.goal_type"
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-primary focus:border-transparent"
                            >
                                <option value="okr">OKR</option>
                                <option value="kpi">KPI</option>
                                <option value="development">Development</option>
                                <option value="project">Project</option>
                            </select>
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-brand-dark mb-2">Category</label>
                            <input
                                v-model="createForm.category"
                                type="text"
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-primary focus:border-transparent"
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-brand-dark mb-2">Start Date</label>
                            <input
                                v-model="createForm.start_date"
                                type="date"
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-primary focus:border-transparent"
                            />
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-brand-dark mb-2">Due Date</label>
                            <input
                                v-model="createForm.due_date"
                                type="date"
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-primary focus:border-transparent"
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-brand-dark mb-2">Target Value</label>
                            <input
                                v-model="createForm.target_value"
                                type="number"
                                step="0.01"
                                min="0"
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-primary focus:border-transparent"
                            />
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-brand-dark mb-2">Unit</label>
                            <input
                                v-model="createForm.unit"
                                type="text"
                                class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-primary focus:border-transparent"
                                placeholder="hours, %, tasks"
                            />
                        </div>
                    </div>

                    <div class="flex justify-end gap-3 pt-2">
                        <button
                            type="button"
                            class="px-4 py-2 border border-gray-300 rounded-lg hover:bg-[var(--color-surface-raised)] transition-colors"
                            @click="closeCreateModal"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            :disabled="createLoading"
                            class="px-4 py-2 bg-brand-primary text-white rounded-lg hover:bg-brand-primary-dark transition-colors disabled:opacity-50"
                        >
                            {{
                                createLoading
                                    ? isEditMode
                                        ? "Updating..."
                                        : "Creating..."
                                    : isEditMode
                                      ? "Update Goal"
                                      : "Create Goal"
                            }}
                        </button>
                    </div>
                </form>
            </MainCard>
        </div>
    </div>
</template>
