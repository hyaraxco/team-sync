import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { debounce } from "@/utils/debounce";

describe("debounce", () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it("coalesces rapid calls and forwards latest arguments after wait", () => {
        const fn = vi.fn();
        const debounced = debounce(fn, 300);

        debounced("first");
        debounced("second");
        vi.advanceTimersByTime(299);
        expect(fn).not.toHaveBeenCalled();

        vi.advanceTimersByTime(1);
        expect(fn).toHaveBeenCalledTimes(1);
        expect(fn).toHaveBeenCalledWith("second");
    });

    it("cancels pending invocation when cancel() is called", () => {
        const fn = vi.fn();
        const debounced = debounce(fn, 250);

        debounced("arg");
        debounced.cancel();
        vi.advanceTimersByTime(300);

        expect(fn).not.toHaveBeenCalled();
    });
});
