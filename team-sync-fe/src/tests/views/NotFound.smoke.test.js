import { enableAutoUnmount, flushPromises, mount } from "@vue/test-utils";
import { afterEach, describe, expect, it } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import NotFound from "@/views/NotFound.vue";

enableAutoUnmount(afterEach);

describe("NotFound smoke", () => {
    it("explains the missing page and lets the user return to the dashboard", async () => {
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [
                { path: "/:pathMatch(.*)*", component: NotFound },
                { path: "/admin/dashboard", component: { render: () => null } },
            ],
        });
        await router.push("/missing-page");
        const wrapper = mount(NotFound, { global: { plugins: [router] } });

        expect(wrapper.get("main h1").text()).toBe("404");
        expect(wrapper.get("main h2").text()).toBe("Page Not Found");
        const link = wrapper.get("main a");
        expect(link.text()).toBe("Back to Dashboard");
        await link.trigger("click");
        await flushPromises();
        expect(router.currentRoute.value.path).toBe("/admin/dashboard");
    });
});
