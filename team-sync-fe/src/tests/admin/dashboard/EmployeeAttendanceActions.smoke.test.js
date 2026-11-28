import { beforeEach, describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";

const { permissions, authStore, attendanceStore, toast, routerLinkStub } = vi.hoisted(() => ({
    permissions: [],
    authStore: { user: { employee_profile: { job_information: { work_location: "office" } } } },
    attendanceStore: {
        todayAttendance: { value: null },
        loading: { value: false },
        fetchTodayAttendance: vi.fn().mockResolvedValue(undefined),
        checkIn: vi.fn().mockResolvedValue(undefined),
        checkOut: vi.fn().mockResolvedValue(undefined),
    },
    toast: { success: vi.fn(), error: vi.fn() },
    routerLinkStub: {
        name: "RouterLink",
        props: ["to"],
        template: '<a :data-route-name="to.name" :data-action="to.query?.action"><slot /></a>',
    },
}));

vi.mock("@/helpers/permissionHelper", () => ({
    can: (permission) => permissions.includes(permission),
    canOneOf: (values) => values.some((permission) => permissions.includes(permission)),
}));
vi.mock("@/stores/auth", () => ({ useAuthStore: () => authStore }));
vi.mock("@/stores/attendance", () => ({ useAttendanceStore: () => attendanceStore }));
vi.mock("@/composables/useToast", () => ({ useToast: () => toast }));
vi.mock("pinia", async (importOriginal) => ({ ...(await importOriginal()), storeToRefs: (store) => store }));
vi.mock("vue-router", () => ({ RouterLink: routerLinkStub }));

import EmployeeAttendanceActions from "@/components/admin/dashboard/EmployeeAttendanceActions.vue";

const mountActions = () => mount(EmployeeAttendanceActions, { global: { stubs: { RouterLink: routerLinkStub } } });

describe("EmployeeAttendanceActions", () => {
    beforeEach(() => {
        permissions.splice(0);
        authStore.user.employee_profile.job_information.work_location = "office";
        attendanceStore.todayAttendance.value = null;
        attendanceStore.loading.value = false;
        attendanceStore.fetchTodayAttendance.mockClear();
        attendanceStore.checkIn.mockReset().mockResolvedValue(undefined);
        attendanceStore.checkOut.mockReset().mockResolvedValue(undefined);
        toast.success.mockClear();
        toast.error.mockClear();
    });

    it("shows only permitted actions for office employees", () => {
        permissions.push("attendance-check-in", "leave-request-create", "attendance-my-attendances");
        const wrapper = mountActions();

        expect(wrapper.get('[data-action-id="clock-in-out"]').text()).toContain("Clock In");
        expect(wrapper.get('[data-action="request-leave"]').exists()).toBe(true);
        expect(attendanceStore.fetchTodayAttendance).toHaveBeenCalled();
    });

    it("hides clock-in for remote employees but keeps permitted leave", () => {
        permissions.push("attendance-check-in", "leave-request-create", "attendance-my-attendances");
        authStore.user.employee_profile.job_information.work_location = "remote";
        const wrapper = mountActions();

        expect(wrapper.find('[data-action-id="clock-in-out"]').exists()).toBe(false);
        expect(wrapper.find('[data-action="request-leave"]').exists()).toBe(true);
    });

    it.each([
        { permission: "attendance-check-out", attendance: null },
        {
            permission: "attendance-check-in",
            attendance: { check_in: new Date(Date.now() - 9 * 60 * 60 * 1000).toISOString() },
        },
    ])("hides the clock action when permission does not match attendance state", ({ permission, attendance }) => {
        permissions.push(permission);
        attendanceStore.todayAttendance.value = attendance;

        expect(mountActions().find('[data-action-id="clock-in-out"]').exists()).toBe(false);
    });

    it("hides the panel when the employee has no eligible actions", () => {
        expect(mountActions().find("h3").exists()).toBe(false);
    });

    it("checks in, refreshes attendance, and reports success", async () => {
        permissions.push("attendance-check-in");
        const wrapper = mountActions();
        await wrapper.get('[data-action-id="clock-in-out"]').trigger("click");

        expect(attendanceStore.checkIn).toHaveBeenCalledWith({ check_in_lat: null, check_in_long: null });
        expect(attendanceStore.fetchTodayAttendance).toHaveBeenCalled();
        expect(toast.success).toHaveBeenCalledWith("Clocked In", "You have successfully clocked in.");
    });

    it("checks out after eight hours and blocks earlier checkout", async () => {
        permissions.push("attendance-check-out");
        attendanceStore.todayAttendance.value = { check_in: new Date(Date.now() - 7 * 60 * 60 * 1000).toISOString() };
        const early = mountActions();
        expect(early.get('[data-action-id="clock-in-out"]').element.disabled).toBe(true);
        early.unmount();

        attendanceStore.todayAttendance.value = { check_in: new Date(Date.now() - 9 * 60 * 60 * 1000).toISOString() };
        const ready = mountActions();
        expect(ready.get('[data-action-id="clock-in-out"]').element.disabled).toBe(false);
        await ready.get('[data-action-id="clock-in-out"]').trigger("click");
        expect(attendanceStore.checkOut).toHaveBeenCalledWith({ check_out_lat: null, check_out_long: null });
    });

    it("reports clock failures", async () => {
        permissions.push("attendance-check-in");
        attendanceStore.checkIn.mockRejectedValueOnce({ response: { data: { message: "Not allowed" } } });
        await mountActions().get('[data-action-id="clock-in-out"]').trigger("click");
        expect(toast.error).toHaveBeenCalledWith("Action Failed", "Not allowed");
    });
});
