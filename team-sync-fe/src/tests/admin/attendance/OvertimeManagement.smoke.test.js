import { beforeEach, describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick, reactive, toRef } from "vue";

const push = vi.fn();
const toastSuccess = vi.fn();
const toastError = vi.fn();

vi.mock("pinia", () => ({
    storeToRefs: (store) => ({
        records: toRef(store, "records"),
        myRecords: toRef(store, "myRecords"),
        summary: toRef(store, "summary"),
        loading: toRef(store, "loading"),
        error: toRef(store, "error"),
        meta: toRef(store, "meta"),
    }),
    defineStore: vi.fn(),
}));

const mockRecords = [
    {
        id: 1,
        staff_member: { user: { name: "Alice Johnson" } },
        date: "2026-05-01",
        start_time: "17:00",
        end_time: "19:00",
        hours: 2.0,
        overtime_type: "workday",
        status: "pending",
        notes: "Project deadline",
    },
    {
        id: 2,
        staff_member: { user: { name: "Bob Smith" } },
        date: "2026-05-03",
        start_time: "08:00",
        end_time: "16:00",
        hours: 8.0,
        overtime_type: "weekend",
        status: "approved",
        approved_by_user: { name: "HR Admin" },
        notes: null,
    },
    {
        id: 3,
        staff_member: { user: { name: "Charlie Brown" } },
        date: "2026-05-02",
        start_time: "17:00",
        end_time: "20:00",
        hours: 3.0,
        overtime_type: "workday",
        status: "rejected",
        rejection_reason: "Not pre-approved by manager before overtime",
    },
];

const mockSummary = {
    total_pending: 5,
    approved_this_month: 12,
    rejected_this_month: 2,
    total_hours_this_month: 34.5,
    by_type: {
        workday: { count: 8, total_hours: 18.5 },
        weekend: { count: 4, total_hours: 16.0 },
    },
};

const mockMeta = {
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 3,
    from: 1,
    to: 3,
};

const mockStore = reactive({
    records: mockRecords,
    myRecords: [],
    summary: mockSummary,
    loading: false,
    error: null,
    meta: mockMeta,
    fetchOvertimeRecords: vi.fn(),
    createOvertime: vi.fn(),
    approveOvertime: vi.fn(),
    rejectOvertime: vi.fn(),
    fetchMyOvertime: vi.fn(),
    fetchOvertimeSummary: vi.fn(),
});

vi.mock("@/stores/overtime", () => ({
    useOvertimeStore: () => mockStore,
}));

vi.mock("@/stores/staffMember", () => ({
    useStaffMemberStore: () => ({
        staffMembers: [],
        fetchAllPaginated: vi.fn(),
    }),
}));

vi.mock("vue-router", () => ({
    useRouter: () => ({ push }),
    useRoute: () => ({ params: {}, query: {} }),
}));

vi.mock("@/composables/useToast", () => ({
    useToast: () => ({
        success: toastSuccess,
        error: toastError,
    }),
}));

vi.mock("@/composables/useSearchFilter", () => ({
    useSearchFilter: ({ fetchFn }) => ({
        filters: reactive({ search: null, status: "" }),
        fetchData: fetchFn,
        handleSearch: vi.fn(),
        handleReset: vi.fn(),
        handlePageChange: vi.fn(),
        handlePerPageChange: vi.fn(),
    }),
}));

vi.mock("@/composables/useConfirmAction", () => ({
    useConfirmAction: ({ _onSuccess }) => ({
        isModalOpen: false,
        selectedItem: null,
        isProcessing: false,
        openModal: vi.fn(),
        closeModal: vi.fn(),
        confirmAction: vi.fn(),
    }),
}));

let currentPermissions = ["overtime-list", "overtime-approve", "overtime-create"];

vi.mock("@/helpers/permissionHelper", () => ({
    can: (permission) => currentPermissions.includes(permission),
}));

vi.mock("@/utils/dateUtils", () => ({
    formatDateShort: (d) => d || "-",
    formatTime: (t) => t || "-",
}));

vi.mock("@/helpers/format", () => ({
    DEFAULT_AVATAR: "/images/avatar-default.svg",
    formatToClientTimezone: (d) => d || "-",
}));

vi.mock("@/components/common/SearchFilter.vue", () => ({
    default: { template: '<div data-testid="search-filter"></div>' },
}));

vi.mock("@/components/common/Pagination.vue", () => ({
    default: { template: '<div data-testid="pagination"></div>' },
}));

vi.mock("@/components/common/EmptyState.vue", () => ({
    default: { template: '<div data-testid="empty-state"></div>', props: ["title", "description"] },
}));

vi.mock("@/components/common/StatsCard.vue", () => ({
    default: {
        template: '<div data-testid="stats-card"><span>{{ value }}</span></div>',
        props: ["title", "value", "iconName", "colorScheme"],
    },
}));

vi.mock("@/components/common/ModalWrapper.vue", () => ({
    default: {
        template: '<div v-if="show" data-testid="modal"><slot /></div>',
        props: ["show", "title"],
    },
}));

import OvertimeManagement from "@/views/admin/attendance/OvertimeManagement.vue";

describe("OvertimeManagement.vue", () => {
    let wrapper;

    beforeEach(() => {
        currentPermissions = ["overtime-list", "overtime-approve", "overtime-create"];
        mockStore.records = mockRecords;
        mockStore.summary = mockSummary;
        mockStore.loading = false;
        mockStore.error = null;

        wrapper = mount(OvertimeManagement, {
            global: {
                stubs: {
                    Pagination: true,
                    EmptyState: true,
                    ModalWrapper: { template: '<div v-if="show"><slot /></div>', props: ["show", "title"] },
                },
            },
        });
    });

    it("renders the page title", () => {
        // Title is now owned by Header.vue, not local h1
        expect(wrapper.find("h1").exists()).toBe(false);
    });

    it("does not render duplicate local h1 title", () => {
        expect(wrapper.find("h1").exists()).toBe(false);
    });

    it("uses baseline card styling", () => {
        expect(wrapper.html()).toContain("var(--color-surface)");
    });

    it("renders table with overtime records", () => {
        expect(wrapper.text()).toContain("Alice Johnson");
        expect(wrapper.text()).toContain("Bob Smith");
        expect(wrapper.text()).toContain("Charlie Brown");
    });

    it("shows status badges for records", () => {
        expect(wrapper.text()).toContain("pending");
        expect(wrapper.text()).toContain("approved");
        expect(wrapper.text()).toContain("rejected");
    });

    it("shows overtime type badges", () => {
        expect(wrapper.text()).toContain("workday");
        expect(wrapper.text()).toContain("weekend");
    });

    it("shows hours for each record", () => {
        expect(wrapper.text()).toContain("2.0h");
        expect(wrapper.text()).toContain("8.0h");
        expect(wrapper.text()).toContain("3.0h");
    });

    it("shows approve and reject buttons for pending records when user has overtime-approve (no overtime-reject required)", () => {
        // currentPermissions has overtime-approve, but NOT overtime-reject
        expect(currentPermissions).toContain("overtime-approve");
        expect(currentPermissions).not.toContain("overtime-reject");

        const approveButtons = wrapper.findAll('button[aria-label="Approve overtime"]');
        const rejectButtons = wrapper.findAll('button[aria-label="Reject overtime"]');

        expect(approveButtons.length).toBe(1);
        expect(rejectButtons.length).toBe(1);
    });

    it("hides approve and reject buttons when user lacks overtime-approve permission", () => {
        currentPermissions = ["overtime-list"];
        const unprivilegedWrapper = mount(OvertimeManagement, {
            global: {
                stubs: {
                    Pagination: true,
                    EmptyState: true,
                    ModalWrapper: { template: '<div v-if="show"><slot /></div>', props: ["show", "title"] },
                },
            },
        });

        const approveButtons = unprivilegedWrapper.findAll('button[aria-label="Approve overtime"]');
        const rejectButtons = unprivilegedWrapper.findAll('button[aria-label="Reject overtime"]');

        expect(approveButtons.length).toBe(0);
        expect(rejectButtons.length).toBe(0);
    });

    it("does not render action buttons for terminal states (approved/rejected)", () => {
        const rows = wrapper.findAll("tbody tr");
        expect(rows.length).toBe(3);

        // Row 1 (pending): has action buttons
        expect(rows[0].find('button[aria-label="Approve overtime"]').exists()).toBe(true);
        expect(rows[0].find('button[aria-label="Reject overtime"]').exists()).toBe(true);

        // Row 2 (approved): shows dash, no action buttons
        expect(rows[1].find('button[aria-label="Approve overtime"]').exists()).toBe(false);
        expect(rows[1].find('button[aria-label="Reject overtime"]').exists()).toBe(false);
        expect(rows[1].text()).toContain("-");

        // Row 3 (rejected): shows dash, no action buttons
        expect(rows[2].find('button[aria-label="Approve overtime"]').exists()).toBe(false);
        expect(rows[2].find('button[aria-label="Reject overtime"]').exists()).toBe(false);
        expect(rows[2].text()).toContain("-");
    });

    it("shows Record Overtime button", () => {
        expect(wrapper.text()).toContain("Record Overtime");
    });

    it("shows status filter via SearchFilter component", () => {
        // SearchFilter component should be present
        const searchFilter = wrapper.find('[data-testid="search-filter"]');
        expect(searchFilter.exists()).toBe(true);
    });

    it("renders create modal with required fields when opened", async () => {
        const createBtn = wrapper.findAll("button").find((b) => b.text().includes("Record Overtime"));
        await createBtn.trigger("click");
        await nextTick();

        expect(wrapper.text()).toContain("Staff Member ID");
        expect(wrapper.text()).toContain("Date");
        expect(wrapper.text()).toContain("Start Time");
        expect(wrapper.text()).toContain("End Time");
        expect(wrapper.text()).toContain("Overtime Type");
    });
});
it("shows overtime creation when embedded and permission allows it", () => {
    currentPermissions = ["overtime-list", "overtime-create"];
    const wrapper = mount(OvertimeManagement, { props: { embedded: true } });
    expect(wrapper.findAll("button").some((button) => button.text().includes("Record Overtime"))).toBe(true);
});
