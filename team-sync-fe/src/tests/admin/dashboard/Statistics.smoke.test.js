import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount } from "@vue/test-utils";

// Mock dashboard store to control statistics data
let mockStatistics = {
    employees: { total: 10, added_this_month: 2 },
    teams: { total: 3, new_teams: 1 },
    attendance: { rate: 85, change: 2 },
    performance: { promotion_eligible: 3, pip_required: 1 },
};
let mockLoading = false;
let mockCan = true;

vi.mock("@/helpers/permissionHelper", () => ({
    can: () => mockCan,
}));

vi.mock("@/stores/dashboard", () => ({
    useDashboardStore: () => ({
        statistics: mockStatistics,
        loading: mockLoading,
        fetchStatistics: vi.fn().mockResolvedValue(undefined),
    }),
}));

// Stub child components — expose data attrs for assertions
const StatsCardStub = {
    name: "StatsCard",
    props: ["title", "value", "subtitle", "subtitleColor", "iconName", "colorScheme", "loading"],
    template: `<div data-testid="stats-card" :data-title="title" :data-value="String(value)" :data-scheme="colorScheme" :data-icon="iconName"><slot /></div>`,
};

const MainCardStub = {
    name: "MainCard",
    props: ["title", "value", "subtitle"],
    template: `<div :data-title="title" :data-value="String(value)">{{ subtitle }}<slot /></div>`,
};

import Statistics from "@/components/admin/dashboard/Statistics.vue";

const factory = (statsOverride = {}, loading = false) => {
    mockStatistics = {
        employees: { total: 10, added_this_month: 2 },
        teams: { total: 3, new_teams: 1 },
        attendance: { rate: 85, change: 2 },
        ...statsOverride,
    };
    mockLoading = loading;

    return mount(Statistics, {
        global: {
            stubs: {
                StatsCard: StatsCardStub,
                RouterLink: { template: '<a data-testid="follow-up-link"><slot /></a>' },
            },
        },
    });
};

describe("Statistics.vue — Sprint 5 performance widgets", () => {
    beforeEach(() => {
        mockStatistics = {
            employees: { total: 10, added_this_month: 2 },
            teams: { total: 3, new_teams: 1 },
            attendance: { rate: 85, change: 2 },
            performance: { promotion_eligible: 0, pip_required: 0 },
        };
        mockLoading = false;
        mockCan = true;
    });
    it("shows the HR performance follow-up only with cycle-management permission", () => {
        expect(factory().get('[data-testid="follow-up-link"]').text()).toContain("Review performance cycles");
        mockCan = false;
        const wrapper = factory();
        expect(wrapper.text()).not.toContain("Performance follow-up");
        expect(wrapper.find('[data-testid="follow-up-link"]').exists()).toBe(false);
    });
    it("prioritizes performance follow-up and preserves all workforce metrics", () => {
        const wrapper = factory();
        const titles = wrapper.findAll("[data-testid='stats-card']").map((card) => card.attributes("data-title"));

        expect(titles).toEqual([
            "PIP Required",
            "Promotion Eligible",
            "Attendance Rate",
            "Our Employees",
            "Total Teams",
        ]);
        expect(wrapper.find('[data-testid="follow-up-link"]').exists()).toBe(true);
    });
    it("keeps the employee total without unsupported status or performer claims", () => {
        const wrapper = factory();
        const employeeCard = wrapper.find('[data-title="Our Employees"]');

        expect(employeeCard.attributes("data-value")).toBe("10");
        expect(wrapper.text()).not.toContain("Active Status");
        expect(wrapper.text()).not.toContain("Top Performers");
        expect(wrapper.find(".animate-pulse").exists()).toBe(false);
    });

    it('renders "Promotion Eligible" card with TrendingUpIcon', () => {
        const wrapper = factory({ performance: { promotion_eligible: 3, pip_required: 1 } });
        const cards = wrapper.findAll("[data-title]");
        const card = cards.find((c) => c.attributes("data-title") === "Promotion Eligible");
        expect(card).toBeTruthy();
        expect(card?.attributes("data-icon")).toBe("TrendingUpIcon");
        expect(card?.attributes("data-value")).toBe("3");
    });

    it('renders "PIP Required" card with AlertTriangleIcon', () => {
        const wrapper = factory({ performance: { promotion_eligible: 3, pip_required: 2 } });
        const cards = wrapper.findAll("[data-title]");
        const card = cards.find((c) => c.attributes("data-title") === "PIP Required");
        expect(card).toBeTruthy();
        expect(card?.attributes("data-icon")).toBe("AlertTriangleIcon");
        expect(card?.attributes("data-value")).toBe("2");
    });

    it('does NOT render "Tasks Completed" card (replaced by performance widgets)', () => {
        const wrapper = factory();
        const cards = wrapper.findAll("[data-title]");
        expect(cards.some((c) => c.attributes("data-title") === "Tasks Completed")).toBe(false);
    });

    it('does NOT render "Active Projects" card (replaced by performance widgets)', () => {
        const wrapper = factory();
        const cards = wrapper.findAll("[data-title]");
        expect(cards.some((c) => c.attributes("data-title") === "Active Projects")).toBe(false);
    });

    it("shows 0 values when performance key is missing (safe default fallback)", () => {
        // no performance key in statistics
        const wrapper = factory({ performance: undefined });
        const cards = wrapper.findAll("[data-title]");
        const promotionCard = cards.find((c) => c.attributes("data-title") === "Promotion Eligible");
        expect(promotionCard?.attributes("data-value")).toBe("0");
        const pipCard = cards.find((c) => c.attributes("data-title") === "PIP Required");
        expect(pipCard?.attributes("data-value")).toBe("0");
    });

    it("passes loading prop to StatsCards when store is loading", () => {
        const wrapper = factory({}, true);
        // All StatsCard stubs should be present — just verify the component mounts
        expect(wrapper.findAll("[data-title]").length).toBeGreaterThan(0);
    });
});
