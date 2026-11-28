import { beforeEach, describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";

import { nextTick } from "vue";
const { routerPushMock, performanceGoalStoreMock, performanceGoalRefs, authState, toastMock } = vi.hoisted(() => ({
    routerPushMock: vi.fn(),
    performanceGoalStoreMock: {
        fetchTeamGoals: vi.fn(),
        fetchTeamGoalAssignees: vi.fn(),
        createGoal: vi.fn(),
    },
    performanceGoalRefs: {
        teamGoals: {
            __v_isRef: true,
            value: [],
        },
        goalsLoading: {
            __v_isRef: true,
            value: false,
        },
        assignees: {
            __v_isRef: true,
            value: [],
        },
        assigneesLoading: {
            __v_isRef: true,
            value: false,
        },
        assigneesError: {
            __v_isRef: true,
            value: null,
        },
    },
    authState: {
        permissions: ["performance-menu", "goal-assign-team"],
    },
    toastMock: {
        success: vi.fn(),
        error: vi.fn(),
    },
}));

vi.mock("@/helpers/permissionHelper", () => ({
    can: (permission) => authState.permissions.includes(permission),
}));

vi.mock("@/composables/useToast", () => ({
    useToast: () => toastMock,
}));

vi.mock("@/stores/performanceGoal", () => ({
    usePerformanceGoalStore: () => performanceGoalStoreMock,
}));

vi.mock("pinia", async (importOriginal) => {
    const actual = await importOriginal();
    return {
        ...actual,
        storeToRefs: () => performanceGoalRefs,
    };
});

vi.mock("vue-router", () => ({
    useRouter: () => ({
        push: routerPushMock,
    }),
}));

import TeamGoals from "@/views/admin/performance/TeamGoals.vue";

const factory = () =>
    mount(TeamGoals, {
        global: {
            stubs: {
                ModalWrapper: {
                    props: ["show", "title"],
                    template: '<div v-if="show" class="modal-wrapper-stub"><h2>{{ title }}</h2><slot /></div>',
                },
            },
        },
    });

describe("TeamGoals smoke", () => {
    beforeEach(() => {
        vi.clearAllMocks();
        performanceGoalRefs.teamGoals.value = [];
        performanceGoalRefs.goalsLoading.value = false;
        performanceGoalRefs.assignees.value = [{ id: 12, name: "Jane Member", job_title: "Developer" }];
        performanceGoalRefs.assigneesLoading.value = false;
        performanceGoalRefs.assigneesError.value = null;
        performanceGoalStoreMock.fetchTeamGoalAssignees.mockResolvedValue(performanceGoalRefs.assignees.value);
        performanceGoalStoreMock.createGoal.mockResolvedValue({ id: 99 });
        authState.permissions = ["performance-menu", "goal-assign-team"];
    });

    it("renders without crashing", () => {
        const wrapper = factory();
        expect(wrapper.exists()).toBe(true);
    });

    it("calls fetchTeamGoals on mount", () => {
        factory();
        expect(performanceGoalStoreMock.fetchTeamGoals).toHaveBeenCalled();
    });

    it("displays loading state", () => {
        performanceGoalRefs.goalsLoading.value = true;
        const wrapper = factory();
        expect(wrapper.find(".animate-spin").exists()).toBe(true);
    });

    it("displays empty state when no goals", () => {
        performanceGoalRefs.teamGoals.value = [];
        const wrapper = factory();
        expect(wrapper.text()).toMatch(/sasaran tim belum tersedia/i);
    });

    it("displays goal cards when data available", () => {
        performanceGoalRefs.teamGoals.value = [
            {
                id: 7,
                title: "Increase sprint throughput",
                description: "Improve delivery output by 15%",
                goal_type: "kpi",
                status: "in_progress",
                completion_percentage: 45,
                due_date: "2026-12-31",
                category: "Engineering",
                assignee: {
                    full_name: "Jane Manager",
                },
            },
        ];

        const wrapper = factory();
        expect(wrapper.text()).toContain("Increase sprint throughput");
        expect(wrapper.text()).toContain("Jane Manager");
    });

    it("exposes Assign Goal modal only with goal-assign-team and submits assigned goal", async () => {
        authState.permissions = ["performance-menu"];
        const readonlyWrapper = factory();
        expect(readonlyWrapper.text()).not.toContain("Assign Goal");

        authState.permissions = ["performance-menu", "goal-assign-team"];
        const wrapper = factory();
        const assignBtn = wrapper.findAll("button").find((b) => b.text().includes("Assign Goal"));
        expect(assignBtn).toBeTruthy();
        await assignBtn.trigger("click");
        await nextTick();

        expect(performanceGoalStoreMock.fetchTeamGoalAssignees).toHaveBeenCalled();
        await wrapper.find('select[name="staff_member_id"]').setValue("12");
        await wrapper.find('input[name="title"]').setValue("Ship Q2 Release");
        await wrapper.find('input[name="start_date"]').setValue("2026-01-01");
        await wrapper.find('input[name="due_date"]').setValue("2026-03-31");
        await wrapper.find("form").trigger("submit");
        await nextTick();
        await Promise.resolve();

        expect(performanceGoalStoreMock.createGoal).toHaveBeenCalledWith(
            expect.objectContaining({
                staff_member_id: 12,
                title: "Ship Q2 Release",
                goal_type: "okr",
            }),
        );
    });
});
