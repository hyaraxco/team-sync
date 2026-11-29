import { beforeEach, describe, expect, it, vi } from "vitest";
import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import UpgradePlan from "@/views/admin/UpgradePlan.vue";
import { useAuthStore } from "@/stores/auth";
import { useSetupStore } from "@/stores/setup";
import { axiosInstance } from "@/plugins/axios";

vi.mock("@/plugins/axios", () => ({
    axiosInstance: {
        get: vi.fn(),
        post: vi.fn(),
    },
}));

describe("UpgradePlan", () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    it("states license terms without presenting unsupported billing or purchase options", () => {
        const wrapper = mount(UpgradePlan);

        expect(wrapper.find("main").exists()).toBe(false);
        expect(wrapper.text()).toContain("license keys to enable features and set the user limit");
        expect(wrapper.text()).toContain("No public plans, billing terms, or purchase route");
        expect(wrapper.text()).toContain("Contact your Team Sync administrator");
        expect(wrapper.findAll("button")).toHaveLength(0);
        expect(wrapper.text()).not.toMatch(/billed yearly|billed monthly|recommended|save \d+%|trial/i);
    });

    it("does not fetch license details when user lacks license-view permission", async () => {
        const authStore = useAuthStore();
        authStore.user = { id: 2, permissions: ["profile-view"] };
        const setupStore = useSetupStore();
        const fetchSpy = vi.spyOn(setupStore, "fetchCurrentLicense");

        const wrapper = mount(UpgradePlan);
        await flushPromises();

        expect(fetchSpy).not.toHaveBeenCalled();
        expect(wrapper.text()).not.toContain("Current organization license");
        expect(wrapper.findAll("button")).toHaveLength(0);
    });

    it("renders verified current license details for authorized users", async () => {
        const authStore = useAuthStore();
        authStore.user = { id: 1, permissions: ["license-view"] };
        axiosInstance.get.mockResolvedValueOnce({
            data: {
                data: {
                    id: 1,
                    company_name: "PT Team Sync Indonesia",
                    contact_email: "ops@teamsync.id",
                    is_active: true,
                    current_users: 18,
                    max_users: 50,
                    expires_at: "2027-01-15T00:00:00Z",
                    features: ["payroll", "performance_reviews"],
                },
            },
        });

        const wrapper = mount(UpgradePlan);
        await flushPromises();

        expect(axiosInstance.get).toHaveBeenCalledWith("/licenses/current");
        expect(wrapper.text()).toContain("Current organization license");
        expect(wrapper.text()).toContain("PT Team Sync Indonesia");
        expect(wrapper.text()).toContain("18 / 50 users");
        expect(wrapper.text()).toContain("ops@teamsync.id");
        expect(wrapper.text()).toContain("payroll");
        expect(wrapper.text()).toContain("performance reviews");
        expect(wrapper.text()).not.toMatch(/billed yearly|billed monthly|recommended|save \d+%|trial/i);
    });

    it("renders empty license state instead of an error alert when /licenses/current returns 404", async () => {
        const authStore = useAuthStore();
        authStore.user = { id: 1, permissions: ["license-view"] };
        axiosInstance.get.mockRejectedValueOnce({ response: { status: 404 } });

        const wrapper = mount(UpgradePlan);
        await flushPromises();

        expect(wrapper.text()).toContain("No active license record is currently registered for this instance.");
        expect(wrapper.text()).not.toContain("Unable to load license");
    });

    it("shows an error alert when fetching the current license fails", async () => {
        const authStore = useAuthStore();
        authStore.user = { id: 1, permissions: ["license-view"] };
        axiosInstance.get.mockRejectedValueOnce({
            response: { status: 500, data: { message: "Unable to verify license status." } },
        });

        const wrapper = mount(UpgradePlan);
        await flushPromises();

        expect(wrapper.text()).toContain("Unable to load license");
        expect(wrapper.text()).toContain("Unable to verify license status.");
    });
});
