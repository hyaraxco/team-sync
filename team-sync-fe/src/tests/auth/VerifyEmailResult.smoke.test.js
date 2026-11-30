import { enableAutoUnmount, flushPromises, mount } from "@vue/test-utils";
import { afterEach, describe, expect, it } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import VerifyEmailResult from "@/views/auth/VerifyEmailResult.vue";

const verificationPath = "/auth/verify-email";

async function render(url) {
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: verificationPath, component: VerifyEmailResult },
            { path: "/auth/login", name: "login", component: { render: () => null } },
        ],
    });
    await router.push(url);
    const wrapper = mount(VerifyEmailResult, { global: { plugins: [router] } });
    return { wrapper, router };
}

enableAutoUnmount(afterEach);

describe("VerifyEmailResult smoke", () => {
    it("confirms successful verification and lets the user sign in", async () => {
        const { wrapper, router } = await render(`${verificationPath}?status=success`);

        expect(wrapper.get("h1").text()).toBe("Email verified");
        expect(wrapper.text()).toContain("You can now sign in to TeamSync.");
        const link = wrapper.get("a");
        expect(link.text()).toBe("Go to sign in");
        await link.trigger("click");
        await flushPromises();
        expect(router.currentRoute.value.path).toBe("/auth/login");
    });

    it.each(["?status=expired", "?status=invalid", ""])(
        "explains how to recover from a failed verification (%j)",
        async (query) => {
            const { wrapper } = await render(`${verificationPath}${query}`);

            expect(wrapper.get("h1").text()).toBe("Link invalid");
            expect(wrapper.text()).toContain("The verification link is invalid or has expired.");
            expect(wrapper.text()).toContain("Please request a new verification email.");
            expect(wrapper.get("a").attributes("href")).toBe("/auth/login");
        },
    );
});
