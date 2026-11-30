import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { h, ref } from "vue";
import { useModalLifecycle } from "@/composables/useModalLifecycle";

const wrappers = [];
let background;
let previousOverflow;

beforeEach(() => {
    previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "auto";
    background = document.createElement("button");
    background.setAttribute("aria-hidden", "false");
    document.body.append(background);
    background.focus();
});

afterEach(() => {
    while (wrappers.length) wrappers.pop().unmount();
    background.remove();
    document.body.style.overflow = previousOverflow;
});

function mountModal(show = ref(false)) {
    const onDismiss = vi.fn(() => { show.value = false; });
    let lifecycle;
    const wrapper = mount({
        setup() {
            const element = ref(null);
            lifecycle = useModalLifecycle(show, element, onDismiss);
            return () => h("div", { ref: element }, [h("button", { onClick: lifecycle.dismiss }, "Close")]);
        },
    }, { attachTo: document.body });
    wrappers.push(wrapper);
    return { wrapper, show, onDismiss, layer: lifecycle.layer };
}

function pressEscape() {
    const event = new KeyboardEvent("keydown", { key: "Escape", bubbles: true, cancelable: true });
    document.activeElement.dispatchEvent(event);
    return event.defaultPrevented;
}

describe("useModalLifecycle", () => {
    it("moves focus on open and restores focus, scrolling, and background attributes on close", async () => {
        const { wrapper, show } = mountModal();
        expect(pressEscape()).toBe(false);

        show.value = true;
        await flushPromises();
        expect(document.activeElement).toBe(wrapper.get("button").element);
        expect(document.body.style.overflow).toBe("hidden");
        expect(background.hasAttribute("inert")).toBe(true);
        expect(background.getAttribute("aria-hidden")).toBe("true");

        show.value = false;
        expect(document.activeElement).toBe(background);
        expect(document.body.style.overflow).toBe("auto");
        expect(background.hasAttribute("inert")).toBe(false);
        expect(background.getAttribute("aria-hidden")).toBe("false");
    });

    it("dismisses only the top modal and returns focus to the underlying modal", async () => {
        const lower = mountModal(ref(true));
        await flushPromises();
        const upper = mountModal(ref(true));
        await flushPromises();

        expect(upper.layer.value).toBeGreaterThan(lower.layer.value);
        await lower.wrapper.get("button").trigger("click");
        expect(lower.onDismiss).not.toHaveBeenCalled();
        expect(pressEscape()).toBe(true);
        expect(upper.onDismiss).toHaveBeenCalledOnce();
        expect(lower.onDismiss).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(lower.wrapper.get("button").element);
        expect(document.body.style.overflow).toBe("hidden");
    });

    it("restores page interaction on unmount and stops handling Escape", async () => {
        const { wrapper, onDismiss } = mountModal(ref(true));
        await flushPromises();
        expect(document.body.style.overflow).toBe("hidden");

        wrappers.pop();
        wrapper.unmount();
        expect(document.body.style.overflow).toBe("auto");
        expect(document.activeElement).toBe(background);
        expect(background.hasAttribute("inert")).toBe(false);
        expect(pressEscape()).toBe(false);
        expect(onDismiss).not.toHaveBeenCalled();
    });

    it("does not activate a modal closed before its opening tick", async () => {
        const { show, onDismiss } = mountModal();
        show.value = true;
        show.value = false;
        await flushPromises();

        expect(document.activeElement).toBe(background);
        expect(document.body.style.overflow).toBe("auto");
        expect(background.hasAttribute("inert")).toBe(false);
        expect(pressEscape()).toBe(false);
        expect(onDismiss).not.toHaveBeenCalled();
    });
});
