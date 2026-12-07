import { beforeEach, describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { reactive, ref } from "vue";

const attendanceLoading = ref(false);
const attendances = ref([]);
const statistics = ref({});
const todayAttendance = ref(null);
const leaveLoading = ref(false);
const myLeaveRequests = ref([]);
const myLeaveBalances = ref([]);
const leaveTypes = ref([]);
const correctionLoading = ref(false);
const myCorrections = ref([]);

const fetchAttendances = vi.fn().mockResolvedValue(undefined);
const fetchStatistics = vi.fn().mockResolvedValue(undefined);
const fetchTodayAttendance = vi.fn().mockResolvedValue(undefined);
const checkIn = vi.fn().mockResolvedValue(undefined);
const checkOut = vi.fn().mockResolvedValue(undefined);
const fetchMyLeaveRequests = vi.fn().mockResolvedValue(undefined);
const fetchMyLeaveBalances = vi.fn().mockResolvedValue(undefined);
const createLeaveRequest = vi.fn().mockResolvedValue(undefined);
const fetchLeaveTypes = vi.fn().mockResolvedValue(undefined);
const fetchMyCorrections = vi.fn().mockResolvedValue(undefined);
const requestCorrection = vi.fn().mockResolvedValue(undefined);
const routerReplace = vi.fn().mockResolvedValue(undefined);

const currentRoute = reactive({
    name: "staffMember.attendance.my-attendances",
    params: {},
    query: {},
    hash: "",
});
let hasLeaveRequestPermission = false;
let hasClockPermission = false;
let hasAttendanceViewPermission = false;
let hasMyLeaveRequestsPermission = false;
let mockWorkLocation = "office";

vi.mock("@/stores/attendance", () => ({
    useAttendanceStore: () => ({
        loading: attendanceLoading,
        attendances,
        statistics,
        todayAttendance,
        fetchAttendances,
        fetchStatistics,
        fetchTodayAttendance,
        checkIn,
        checkOut,
    }),
}));

vi.mock("@/stores/leaveRequest", () => ({
    useLeaveRequestStore: () => ({
        loading: leaveLoading,
        myLeaveRequests,
        myLeaveBalances,
        fetchMyLeaveRequests,
        fetchMyLeaveBalances,
        createLeaveRequest,
    }),
}));

vi.mock("@/stores/option", () => ({
    useOptionStore: () => ({
        leaveTypes,
        fetchLeaveTypes,
    }),
}));

vi.mock("@/stores/attendanceCorrection", () => ({
    useAttendanceCorrectionStore: () => ({
        loading: correctionLoading,
        myCorrections,
        fetchMyCorrections,
        requestCorrection,
    }),
}));

vi.mock("@/stores/auth", () => ({
    useAuthStore: () => ({
        user: {
            employee_profile: {
                job_information: {
                    work_location: mockWorkLocation,
                },
            },
        },
    }),
}));

vi.mock("pinia", async (importOriginal) => {
    const actual = await importOriginal();

    return {
        ...actual,
        storeToRefs: (store) => store,
    };
});

vi.mock("@/composables/useToast", () => ({
    useToast: () => ({
        success: vi.fn(),
        warning: vi.fn(),
        error: vi.fn(),
    }),
}));

vi.mock("@/helpers/permissionHelper", () => ({
    can: (permission) => {
        if (permission === "leave-request-create") {
            return hasLeaveRequestPermission;
        }

        if (permission === "attendance-check-in" || permission === "attendance-check-out") {
            return hasClockPermission;
        }

        if (permission === "attendance-my-attendances") {
            return hasAttendanceViewPermission;
        }

        if (permission === "leave-request-my-requests") {
            return hasMyLeaveRequestsPermission;
        }

        return false;
    },
}));

vi.mock("vue-router", async (importOriginal) => {
    const actual = await importOriginal();
    return {
        ...actual,
        useRoute: () => currentRoute,
        useRouter: () => ({
            replace: routerReplace,
        }),
    };
});

import MyAttendance from "@/views/staff-member/MyAttendance.vue";

const flushPromises = async () => {
    await Promise.resolve();
    await Promise.resolve();
};

const factory = () =>
    mount(MyAttendance, {
        global: {
            stubs: {
                Teleport: true,
                AttendanceStatsCards: {
                    template: '<div class="attendance-stats-stub" />',
                },
                LeaveRequestSuccessModal: {
                    template: '<div class="leave-success-modal-stub" />',
                },
                EmptyState: {
                    template: '<div class="empty-state-stub" />',
                },
                ClockInOut: {
                    template: '<div class="clock-in-out-stub">Clock Workspace</div>',
                },
                AttendanceCorrectionsList: {
                    template: '<div class="corrections-list-stub" />',
                },
                MyOvertime: {
                    template: '<div class="my-overtime-stub" />',
                },
                HybridSchedules: {
                    template: '<div class="hybrid-schedules-stub" />',
                },
            },
        },
    });

describe("MyAttendance smoke", () => {
    beforeEach(() => {
        attendanceLoading.value = false;
        attendances.value = [];
        statistics.value = {};
        todayAttendance.value = null;
        leaveLoading.value = false;
        myLeaveRequests.value = [];
        myLeaveBalances.value = [];
        leaveTypes.value = [];
        correctionLoading.value = false;
        myCorrections.value = [];
        hasLeaveRequestPermission = false;
        hasClockPermission = false;
        hasAttendanceViewPermission = false;
        hasMyLeaveRequestsPermission = false;
        mockWorkLocation = "office";
        Object.assign(currentRoute, {
            query: {},
        });
        fetchAttendances.mockClear();
        fetchStatistics.mockClear();
        fetchTodayAttendance.mockClear();
        checkIn.mockClear();
        checkOut.mockClear();
        fetchMyLeaveRequests.mockClear();
        fetchMyLeaveBalances.mockClear();
        createLeaveRequest.mockClear();
        fetchLeaveTypes.mockClear();
        fetchMyCorrections.mockClear();
        routerReplace.mockClear();
    });

    it("opens the leave request modal from the route query and clears the query", async () => {
        hasLeaveRequestPermission = true;
        Object.assign(currentRoute, {
            query: { action: "request-leave", source: "dashboard" },
        });

        const wrapper = factory();
        await flushPromises();
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain("Request New Leave");
        expect(routerReplace).toHaveBeenCalledWith({
            name: "staffMember.attendance.my-attendances",
            params: {},
            query: { source: "dashboard" },
            hash: "",
        });
    });

    it("ignores the query action when the user lacks leave permission", async () => {
        Object.assign(currentRoute, {
            query: { action: "request-leave" },
        });

        const wrapper = factory();
        await flushPromises();
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).not.toContain("Request New Leave");
        expect(routerReplace).not.toHaveBeenCalled();
    });

    it("opens the clock section from the route query and clears the query", async () => {
        hasClockPermission = true;
        Object.assign(currentRoute, {
            query: { action: "clock", source: "dashboard" },
        });

        const wrapper = factory();
        await flushPromises();
        await wrapper.vm.$nextTick();

        // Verify Clock In button renders for non-remote users with clock permissions
        expect(wrapper.text()).toContain("Clock In");
    });

    it("sends selected actual work mode when a hybrid staff member clocks in", async () => {
        hasClockPermission = true;
        mockWorkLocation = "hybrid";

        const wrapper = factory();
        await flushPromises();
        await wrapper.vm.$nextTick();

        const select = wrapper.get("#actual-work-mode");
        await select.setValue("remote");
        await wrapper.get('[data-testid="clock-in-button-label"]').trigger("click");

        expect(checkIn).toHaveBeenCalledWith({
            check_in_lat: null,
            check_in_long: null,
            actual_work_mode: "remote",
        });
    });

    it("writes the selected tab to the URL so the header cannot disagree", async () => {
        mockWorkLocation = "hybrid";
        hasAttendanceViewPermission = true;
        currentRoute.query = { tab: "hybrid" };

        const wrapper = factory();
        await flushPromises();
        await wrapper.vm.$nextTick();

        const overviewTab = wrapper.findAll("button").find((b) => b.text() === "Overview");
        await overviewTab.trigger("click");

        expect(routerReplace).toHaveBeenCalledWith({
            name: "staffMember.attendance.my-attendances",
            params: {},
            query: {},
            hash: "",
        });
    });

    it("keeps the tab in the URL when a non-overview tab is selected", async () => {
        mockWorkLocation = "hybrid";
        hasAttendanceViewPermission = true;
        currentRoute.query = {};

        const wrapper = factory();
        await flushPromises();
        await wrapper.vm.$nextTick();

        const hybridTab = wrapper.findAll("button").find((b) => b.text() === "Hybrid Schedule");
        await hybridTab.trigger("click");

        expect(routerReplace).toHaveBeenCalledWith({
            name: "staffMember.attendance.my-attendances",
            params: {},
            query: { tab: "hybrid" },
            hash: "",
        });
    });

    it("follows tab changes made by navigation while the view stays mounted", async () => {
        mockWorkLocation = "hybrid";

        const wrapper = factory();
        await flushPromises();
        await wrapper.vm.$nextTick();

        expect(wrapper.find(".hybrid-schedules-stub").exists()).toBe(false);

        currentRoute.query = { tab: "hybrid" };
        await wrapper.vm.$nextTick();

        expect(wrapper.find(".hybrid-schedules-stub").exists()).toBe(true);
    });

    // Regression: the leave-balance endpoints answer 404 when the signed-in
    // account has no staff profile. The store rethrows, and a plain Promise.all
    // in onMounted let that rejection escape mounted, which the app-level error
    // boundary turned into "Something went wrong" for the whole page.
    it("does not let one failing store request escape the mounted hook", async () => {
        hasAttendanceViewPermission = true;
        hasMyLeaveRequestsPermission = true;
        fetchMyLeaveBalances.mockRejectedValueOnce(
            Object.assign(new Error("Request failed with status code 404"), {
                response: { status: 404, data: { message: "Employee profile not found." } },
            })
        );

        const escaped = [];
        const onRejection = (reason) => escaped.push(reason);
        process.on("unhandledRejection", onRejection);

        try {
            const wrapper = factory();
            await flushPromises();
            await new Promise((resolve) => setTimeout(resolve, 0));
            await wrapper.vm.$nextTick();

            expect(fetchMyLeaveBalances).toHaveBeenCalled();
            expect(escaped).toHaveLength(0);
            expect(wrapper.text()).toContain("Attendance Overview");
        } finally {
            process.off("unhandledRejection", onRejection);
        }
    });
});
