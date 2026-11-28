<script setup>
import { ref, computed, onMounted, onUnmounted, watch } from "vue";
import { RouterLink } from "vue-router";
import { storeToRefs } from "pinia";
import { Send } from "lucide-vue-next";
import { can } from "@/helpers/permissionHelper";
import { usePerformanceFeedbackStore } from "@/stores/performanceFeedback";
import { usePerformanceGoalStore } from "@/stores/performanceGoal";
import { useAuthStore } from "@/stores/auth";
import MainCard from "@/components/common/MainCard.vue";
import EmptyState from "@/components/common/EmptyState.vue";
import Alert from "@/components/common/Alert.vue";
import { useToast } from "@/composables/useToast";

const performanceFeedbackStore = usePerformanceFeedbackStore();
const performanceGoalStore = usePerformanceGoalStore();
const authStore = useAuthStore();
const toast = useToast();

const { feedbackLoading, recipients, recipientsLoading, recipientsError } = storeToRefs(performanceFeedbackStore);
const canGiveFeedback = computed(() => can("feedback-give"));
const errorMessage = ref("");
const recipientGoals = ref([]);

const defaultFormData = () => ({
    staff_member_id: "",
    feedback_type: "positive",
    category: "",
    content: "",
    is_private: false,
    linked_goal_id: "",
});

const formData = ref(defaultFormData());

const linkableGoals = computed(() => {
    if (!formData.value.staff_member_id) {
        return [];
    }
    const selectedId = Number(formData.value.staff_member_id);
    return recipientGoals.value.filter((goal) => Number(goal.staff_member_id) === selectedId);
});

let recipientGoalRequestToken = 0;
let recipientGoalAbortController = null;

watch(
    () => formData.value.staff_member_id,
    async (recipientId) => {
        formData.value.linked_goal_id = "";
        recipientGoals.value = [];
        recipientGoalAbortController?.abort();
        recipientGoalAbortController = null;
        const requestToken = ++recipientGoalRequestToken;
        if (!recipientId) {
            return;
        }
        const controller = new AbortController();
        recipientGoalAbortController = controller;
        try {
            const goals = await performanceGoalStore.fetchLinkableGoals(Number(recipientId), controller.signal);
            if (requestToken === recipientGoalRequestToken && Number(formData.value.staff_member_id) === Number(recipientId)) {
                recipientGoals.value = goals;
            }
        } catch {
            // Goal linking is optional; recipient selection remains usable
        }
    },
);

onUnmounted(() => {
    recipientGoalAbortController?.abort();
});
const isFormValid = computed(() => {
    return !!formData.value.staff_member_id && !!formData.value.feedback_type && !!formData.value.content.trim();
});

const resetForm = () => {
    formData.value = defaultFormData();
};

const submitFeedback = async () => {
    if (!isFormValid.value) {
        return;
    }

    errorMessage.value = "";

    try {
        await performanceFeedbackStore.createFeedback({
            ...formData.value,
            linked_goal_id: formData.value.linked_goal_id || null,
        });

        toast.success("Feedback sent", "Your feedback has been submitted successfully.");
        resetForm();
    } catch (error) {
        errorMessage.value =
            performanceFeedbackStore.error || error?.response?.data?.message || "Failed to submit feedback.";
        toast.error("Failed to send feedback", errorMessage.value);
    }
};

const loadRecipients = async () => {
    try {
        await performanceFeedbackStore.fetchFeedbackRecipients();
    } catch {
        // recipientsError is tracked in store state for inline Alert + Retry
    }
};

const recipientDisplayName = (recipient) => {
    const name = recipient.name || recipient.user?.name || recipient.full_name || recipient.code || "Employee";
    return recipient.job_title ? `${name} — ${recipient.job_title}` : name;
};

onMounted(async () => {
    await loadRecipients();
});
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <h1 class="text-3xl font-bold text-brand-dark">Give Feedback</h1>
                <p class="text-brand-light mt-1">
                    Provide meaningful feedback to your team members
                    <span v-if="authStore.user?.name">as {{ authStore.user.name }}</span>
                </p>
            </div>
            <nav aria-label="Feedback views" class="flex flex-wrap items-center gap-2">
                <RouterLink
                    :to="{ name: 'admin.performance.feedback.received' }"
                    class="px-4 py-2 rounded-lg border border-brand-border bg-[var(--color-surface)] text-brand-dark hover:bg-[var(--color-surface-overlay)] text-sm font-semibold transition-colors"
                >
                    Received
                </RouterLink>
                <RouterLink
                    v-if="canGiveFeedback"
                    :to="{ name: 'admin.performance.feedback.given' }"
                    class="px-4 py-2 rounded-lg border border-brand-border bg-[var(--color-surface)] text-brand-dark hover:bg-[var(--color-surface-overlay)] text-sm font-semibold transition-colors"
                >
                    Given
                </RouterLink>
            </nav>
        </div>

        <Alert v-if="errorMessage" type="danger" title="Unable to send feedback" :message="errorMessage" :show="Boolean(errorMessage)" />

        <MainCard>
            <div v-if="recipientsLoading" role="status" class="flex justify-center items-center py-12">
                <div class="animate-spin rounded-full h-12 w-12 border-b-2 border-brand-primary"></div>
                <span class="sr-only">Loading feedback recipients...</span>
            </div>

            <div v-else-if="recipientsError" class="space-y-4">
                <Alert type="danger" title="Unable to load feedback recipients" :message="recipientsError" :show="true" />
                <button
                    type="button"
                    class="btn-secondary cursor-pointer"
                    @click="loadRecipients"
                >
                    Retry
                </button>
            </div>

            <EmptyState
                v-else-if="!recipients.length"
                icon="Users"
                title="Karyawan belum tersedia"
                subtitle="Belum ada karyawan yang bisa menerima feedback saat ini."
            />
            <form v-else class="space-y-6" @submit.prevent="submitFeedback">
                <div>
                    <label for="feedback_staff_member_id" class="block text-sm font-medium text-brand-dark mb-2">Employee *</label>
                    <select
                        id="feedback_staff_member_id"
                        v-model="formData.staff_member_id"
                        name="staff_member_id"
                        required
                        class="w-full px-4 py-2 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary cursor-pointer"
                    >
                        <option value="">Select an employee</option>
                        <option
                            v-for="recipient in recipients"
                            :key="recipient.id"
                            :value="String(recipient.id)"
                        >
                            {{ recipientDisplayName(recipient) }}
                        </option>
                    </select>
                </div>
                <div>
                    <label for="feedback_type" class="block text-sm font-medium text-brand-dark mb-2">Feedback Type *</label>
                    <select
                        id="feedback_type"
                        v-model="formData.feedback_type"
                        name="feedback_type"
                        required
                        class="w-full px-4 py-2 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary cursor-pointer"
                    >
                        <option value="positive">Positive</option>
                        <option value="constructive">Constructive</option>
                        <option value="general">General</option>
                    </select>
                </div>

                <div>
                    <label for="feedback_category" class="block text-sm font-medium text-brand-dark mb-2">Category</label>
                    <input
                        id="feedback_category"
                        v-model="formData.category"
                        name="category"
                        type="text"
                        placeholder="e.g., Communication, Technical Skills"
                        class="w-full px-4 py-2 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                    />
                </div>

                <div>
                    <label for="feedback_content" class="block text-sm font-medium text-brand-dark mb-2">Feedback *</label>
                    <textarea
                        id="feedback_content"
                        v-model="formData.content"
                        name="content"
                        required
                        rows="6"
                        placeholder="Write your feedback here..."
                        class="w-full px-4 py-2 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                    ></textarea>
                </div>

                <div>
                    <label for="feedback_linked_goal_id" class="block text-sm font-medium text-brand-dark mb-2">Linked Goal (Optional)</label>
                    <select
                        id="feedback_linked_goal_id"
                        v-model="formData.linked_goal_id"
                        name="linked_goal_id"
                        class="w-full px-4 py-2 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary cursor-pointer"
                    >
                        <option value="">
                            {{ formData.staff_member_id ? "Not linked to any goal" : "Select an employee first" }}
                        </option>
                        <option v-for="goal in linkableGoals" :key="goal.id" :value="String(goal.id)">
                            {{ goal.title }}
                        </option>
                    </select>
                </div>

                <div class="flex items-center gap-2">
                    <input
                        id="is_private"
                        v-model="formData.is_private"
                        name="is_private"
                        type="checkbox"
                        class="w-4 h-4 text-brand-primary border-brand-border rounded focus:ring-brand-primary"
                    />
                    <label for="is_private" class="text-sm text-brand-dark">
                        Make this feedback private (visible only to employee and their manager)
                    </label>
                </div>

                <div class="flex items-center gap-4 pt-6 border-t border-brand-border">
                    <button
                        type="submit"
                        :disabled="!isFormValid || feedbackLoading"
                        class="flex items-center gap-2 px-6 py-3 bg-primary-700 text-white rounded-lg hover:bg-primary-800 transition-colors disabled:opacity-50 disabled:cursor-not-allowed font-semibold text-sm cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary"
                    >
                        <Send class="w-5 h-5" />
                        {{ feedbackLoading ? "Sending..." : "Send Feedback" }}
                    </button>
                </div>
            </form>
        </MainCard>
    </div>
</template>
