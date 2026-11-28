<script setup>
import { ref, onMounted, computed } from "vue";
import { RouterLink } from "vue-router";
import { storeToRefs } from "pinia";
import { usePerformanceFeedbackStore } from "@/stores/performanceFeedback";
import { ThumbsUp, AlertCircle, MessageCircle, EyeOff } from "lucide-vue-next";
import { can } from "@/helpers/permissionHelper";
import MainCard from "@/components/common/MainCard.vue";
import EmptyState from "@/components/common/EmptyState.vue";
import StatusBadge from "@/components/common/StatusBadge.vue";

const feedbackStore = usePerformanceFeedbackStore();
const { givenFeedback, feedbackLoading, error } = storeToRefs(feedbackStore);
const canGiveFeedback = computed(() => can("feedback-give"));

const selectedType = ref("all");
const selectedCategory = ref("all");

const filteredFeedback = computed(() => {
    let feedback = givenFeedback.value;
    if (selectedType.value !== "all") {
        feedback = feedback.filter((f) => f.feedback_type === selectedType.value);
    }
    if (selectedCategory.value !== "all") {
        feedback = feedback.filter((f) => f.category === selectedCategory.value);
    }
    return feedback;
});

const categories = computed(() => {
    const uniqueCategories = [...new Set(givenFeedback.value.map((f) => f.category).filter(Boolean))];
    return uniqueCategories;
});

const feedbackTypeConfig = {
    positive: {
        icon: ThumbsUp,
        color: "bg-green-100 text-green-700 border-green-200",
        iconColor: "text-green-600",
    },
    constructive: {
        icon: AlertCircle,
        color: "bg-yellow-100 text-yellow-700 border-yellow-200",
        iconColor: "text-yellow-600",
    },
    general: {
        icon: MessageCircle,
        color: "bg-blue-100 text-blue-700 border-blue-200",
        iconColor: "text-blue-600",
    },
};

onMounted(async () => {
    await loadGivenFeedback();
});
const loadGivenFeedback = async () => {
    try {
        await feedbackStore.fetchGivenFeedback();
    } catch {
        // Store error is rendered inline
    }
};

</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <h1 class="text-3xl font-bold text-brand-dark">Feedback Given</h1>
                <p class="text-brand-light mt-1">View and track feedback you have shared with colleagues</p>
            </div>
            <nav aria-label="Feedback views" class="flex flex-wrap items-center gap-2">
                <RouterLink
                    :to="{ name: 'admin.performance.feedback.received' }"
                    class="px-4 py-2 rounded-lg border border-brand-border bg-[var(--color-surface)] text-brand-dark hover:bg-[var(--color-surface-overlay)] text-sm font-semibold transition-colors"
                >
                    Feedback Received
                </RouterLink>
                <RouterLink
                    v-if="canGiveFeedback"
                    :to="{ name: 'admin.performance.feedback.give' }"
                    class="px-4 py-2 rounded-lg bg-primary-700 text-white hover:bg-primary-800 text-sm font-semibold transition-colors"
                >
                    Give Feedback
                </RouterLink>
            </nav>
        </div>

        <div class="bg-[var(--color-surface)] border border-brand-border rounded-2xl p-4 sm:p-6 space-y-6">
            <div class="flex flex-wrap items-center gap-4 pb-4 border-b border-brand-border">
                <div class="flex-1 min-w-[200px]">
                    <label class="block text-xs font-semibold text-brand-light uppercase tracking-wide mb-1.5">Feedback Type</label>
                    <select
                        v-model="selectedType"
                        aria-label="Filter by feedback type"
                        class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus:ring-2 focus:ring-brand-primary"
                    >
                        <option value="all">All Types</option>
                        <option value="positive">Positive</option>
                        <option value="constructive">Constructive</option>
                        <option value="general">General</option>
                    </select>
                </div>
                <div class="flex-1 min-w-[200px]">
                    <label class="block text-xs font-semibold text-brand-light uppercase tracking-wide mb-1.5">Category</label>
                    <select
                        v-model="selectedCategory"
                        aria-label="Filter by category"
                        class="w-full px-4 py-2.5 border border-brand-border bg-[var(--color-surface)] text-brand-dark rounded-xl text-sm focus:ring-2 focus:ring-brand-primary"
                    >
                        <option value="all">All Categories</option>
                        <option v-for="category in categories" :key="category" :value="category">
                            {{ category }}
                        </option>
                    </select>
                </div>
            </div>

            <div v-if="feedbackLoading" role="status" class="flex justify-center items-center py-12">
                <div class="animate-spin rounded-full h-8 w-8 border-b-2 border-brand-primary"></div>
                <span class="sr-only">Loading given feedback...</span>
            </div>

            <div v-else-if="error" class="space-y-4">
                <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">
                    {{ error }}
                </div>
                <button type="button" class="btn-secondary cursor-pointer" @click="loadGivenFeedback">
                    Retry
                </button>
            </div>

        <div v-else-if="filteredFeedback.length > 0" class="space-y-4">
            <div v-for="(feedback, index) in filteredFeedback" :key="feedback.id" class="relative">
                <div
                    v-if="index < filteredFeedback.length - 1"
                    class="absolute left-6 top-16 bottom-0 w-0.5 bg-[var(--color-border-default)]"
                ></div>

                <MainCard class="relative hover:ring-2 hover:ring-brand-primary/20 transition-shadow duration-200">
                    <div
                        class="absolute left-0 top-6 w-12 h-12 rounded-full flex items-center justify-center border-4 border-[var(--color-surface)]"
                        :class="feedbackTypeConfig[feedback.feedback_type]?.color"
                    >
                        <component
                            :is="feedbackTypeConfig[feedback.feedback_type]?.icon"
                            class="w-6 h-6"
                            :class="feedbackTypeConfig[feedback.feedback_type]?.iconColor"
                        />
                    </div>

                    <div class="ml-16">
                        <div class="flex items-start justify-between mb-3">
                            <div class="flex-1">
                                <div class="flex items-center gap-3 mb-1">
                                    <h3 class="text-lg font-semibold text-brand-dark">
                                        {{ feedback.receiver?.full_name || "Unknown Recipient" }}
                                    </h3>
                                    <StatusBadge :value="feedback.feedback_type" type="status" />
                                    <span
                                        v-if="feedback.is_private"
                                        class="flex items-center gap-1 px-2 py-1 bg-[var(--color-surface-overlay)] text-brand-dark border border-brand-border rounded text-xs"
                                    >
                                        <EyeOff class="w-3 h-3" />
                                        Private
                                    </span>
                                </div>
                                <div class="flex items-center gap-4 text-sm text-brand-light">
                                    <span>{{ new Date(feedback.created_at).toLocaleDateString() }}</span>
                                    <span v-if="feedback.category" class="flex items-center gap-1">
                                        <span class="w-1.5 h-1.5 rounded-full bg-brand-light"></span>
                                        {{ feedback.category }}
                                    </span>
                                    <span v-if="feedback.linked_goal_id" class="flex items-center gap-1">
                                        <span class="w-1.5 h-1.5 rounded-full bg-brand-light"></span>
                                        Linked to Goal
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="bg-[var(--color-surface-raised)] rounded-lg p-4 border border-brand-border">
                            <p class="text-brand-dark leading-relaxed whitespace-pre-wrap">
                                {{ feedback.content }}
                            </p>
                        </div>
                    </div>
                </MainCard>
            </div>
        </div>

            <div v-else class="py-12">
                <EmptyState
                    icon="MessageSquare"
                    title="Belum ada feedback diberikan"
                    subtitle="You haven't given any feedback yet"
                    size="lg"
                />
            </div>
        </div>
    </div>
</template>
