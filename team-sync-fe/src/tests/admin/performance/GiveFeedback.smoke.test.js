import { beforeEach, describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick } from "vue";

const {
    performanceFeedbackStoreMock,
    performanceGoalStoreMock,
    performanceFeedbackRefs,
    performanceGoalRefs,
    authStoreMock,
    routerLinkStub,
    toastSuccessMock,
    toastErrorMock,
} = vi.hoisted(() => ({
    performanceFeedbackStoreMock: {
        createFeedback: vi.fn(),
        fetchFeedbackRecipients: vi.fn(),
        error: null,
    },
    performanceGoalStoreMock: {
        fetchLinkableGoals: vi.fn(),
    },
    performanceFeedbackRefs: {
        feedbackLoading: {
            __v_isRef: true,
            value: false,
        },
        recipients: {
            __v_isRef: true,
            value: [],
        },
        recipientsLoading: {
            __v_isRef: true,
            value: false,
        },
        recipientsError: {
            __v_isRef: true,
            value: null,
        },
    },
    performanceGoalRefs: {},
    authStoreMock: {
        user: {
            id: 1,
            name: "HR Admin",
            permissions: ["performance-menu", "feedback-give", "goal-assign-team"],
        },
    },
    routerLinkStub: {
        name: "RouterLink",
        props: ["to"],
        template: '<a class="router-link-stub"><slot /></a>',
    },
    toastSuccessMock: vi.fn(),
    toastErrorMock: vi.fn(),
}));

vi.mock("@/stores/performanceFeedback", () => ({
    usePerformanceFeedbackStore: () => performanceFeedbackStoreMock,
}));

vi.mock("@/stores/performanceGoal", () => ({
    usePerformanceGoalStore: () => performanceGoalStoreMock,
}));

vi.mock("@/stores/auth", () => ({
    useAuthStore: () => authStoreMock,
}));

vi.mock("@/composables/useToast", () => ({
    useToast: () => ({
        success: toastSuccessMock,
        error: toastErrorMock,
    }),
}));

vi.mock("vue-router", () => ({
    RouterLink: routerLinkStub,
}));

vi.mock("pinia", async (importOriginal) => {
    const actual = await importOriginal();
    return {
        ...actual,
        storeToRefs: (store) => {
            if (store === performanceFeedbackStoreMock) {
                return performanceFeedbackRefs;
            }
            if (store === performanceGoalStoreMock) {
                return performanceGoalRefs;
            }
            return {};
        },
    };
});

import GiveFeedback from "@/views/admin/performance/GiveFeedback.vue";

const factory = () =>
    mount(GiveFeedback, {
        global: {
            stubs: {
                RouterLink: routerLinkStub,
            },
        },
    });

const flushAsync = async () => {
    await nextTick();
    await Promise.resolve();
    await nextTick();
};

describe("GiveFeedback smoke", () => {
    beforeEach(() => {
        vi.clearAllMocks();
        performanceFeedbackRefs.feedbackLoading.value = false;
        performanceFeedbackRefs.recipientsLoading.value = false;
        performanceFeedbackRefs.recipientsError.value = null;
        performanceFeedbackStoreMock.error = null;
        performanceFeedbackRefs.recipients.value = [
            {
                id: 10,
                name: "Jane Employee",
                job_title: "Developer",
            },
        ];
        performanceFeedbackStoreMock.createFeedback.mockResolvedValue({
            id: 111,
        });
        performanceFeedbackStoreMock.fetchFeedbackRecipients.mockResolvedValue(performanceFeedbackRefs.recipients.value);
        performanceGoalStoreMock.fetchLinkableGoals.mockImplementation(async (staffMemberId) => {
            if (Number(staffMemberId) === 10) {
                return [{ id: 99, staff_member_id: 10, title: "Improve communication", status: "in_progress" }];
            }
            return [{ id: 100, staff_member_id: 22, title: "Other employee goal", status: "in_progress" }];
        });
        authStoreMock.user = {
            id: 1,
            name: "HR Admin",
            permissions: ["performance-menu", "feedback-give"],
        };
    });

    it("renders without crashing", () => {
        const wrapper = factory();
        expect(wrapper.exists()).toBe(true);
    });

    it("calls fetchFeedbackRecipients on mount", async () => {
        factory();
        await flushAsync();
        expect(performanceFeedbackStoreMock.fetchFeedbackRecipients).toHaveBeenCalled();
    });

    it("shows inline retry error when recipients fail to load", async () => {
        performanceFeedbackRefs.recipients.value = [];
        performanceFeedbackRefs.recipientsError.value = "Forbidden";
        const wrapper = factory();
        await flushAsync();

        expect(wrapper.text()).toContain("Unable to load feedback recipients");
        const retryBtn = wrapper.findAll("button").find((b) => b.text().trim() === "Retry");
        expect(retryBtn).toBeTruthy();
        await retryBtn.trigger("click");
        expect(performanceFeedbackStoreMock.fetchFeedbackRecipients).toHaveBeenCalledTimes(2);
    });

    it("displays form fields", () => {
        const wrapper = factory();
        expect(wrapper.find('select[name="staff_member_id"]').exists()).toBe(true);
        expect(wrapper.find('select[name="feedback_type"]').exists()).toBe(true);
        expect(wrapper.find('textarea[name="content"]').exists()).toBe(true);
    });

    it("submit button disabled when form incomplete", () => {
        const wrapper = factory();
        const submitButton = wrapper.find('button[type="submit"]');
        expect(submitButton.attributes("disabled")).toBeDefined();
    });

    it("fetches linkable goals per selected recipient and ignores stale out-of-order responses", async () => {
        let resolveFirst;
        performanceGoalStoreMock.fetchLinkableGoals
            .mockImplementationOnce(
                () =>
                    new Promise((resolve) => {
                        resolveFirst = resolve;
                    }),
            )
            .mockResolvedValueOnce([{ id: 100, staff_member_id: 22, title: "Second recipient goal", status: "in_progress" }]);

        performanceFeedbackRefs.recipients.value = [
            { id: 10, name: "Jane Employee", job_title: "Developer" },
            { id: 22, name: "Budi Staff", job_title: "QA" },
        ];

        const wrapper = factory();
        await flushAsync();
        expect(performanceGoalStoreMock.fetchLinkableGoals).not.toHaveBeenCalled();

        await wrapper.find('select[name="staff_member_id"]').setValue("10");
        await wrapper.find('select[name="staff_member_id"]').setValue("22");
        await flushAsync();

        resolveFirst([{ id: 99, staff_member_id: 10, title: "Stale first goal", status: "in_progress" }]);
        await flushAsync();

        const goalSelectText = wrapper.find('select[name="linked_goal_id"]').text();
        expect(goalSelectText).toContain("Second recipient goal");
        expect(goalSelectText).not.toContain("Stale first goal");
    });

    it("submits feedback via store action", async () => {
        const wrapper = factory();
        await wrapper.find('select[name="staff_member_id"]').setValue("10");
        await flushAsync();
        await wrapper.find('select[name="feedback_type"]').setValue("positive");
        await wrapper.find('textarea[name="content"]').setValue("Great teamwork.");
        await wrapper.find('input[name="category"]').setValue("Teamwork");
        await wrapper.find('select[name="linked_goal_id"]').setValue("99");

        await wrapper.find("form").trigger("submit");
        await flushAsync();

        expect(performanceFeedbackStoreMock.createFeedback).toHaveBeenCalledWith({
            staff_member_id: "10",
            feedback_type: "positive",
            category: "Teamwork",
            content: "Great teamwork.",
            is_private: false,
            linked_goal_id: "99",
        });
        expect(toastSuccessMock).toHaveBeenCalled();
    });
});
