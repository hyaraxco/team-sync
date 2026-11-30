import { describe, expect, it, vi } from "vitest";
import { useRejectWithReason } from "@/composables/useRejectWithReason";

const item = { id: 42 };
const validReason = "Not enough information";

function expectClosed(flow) {
    expect(flow.showRejectModal.value).toBe(false);
    expect(flow.rejectingItem.value).toBeNull();
    expect(flow.rejectReason.value).toBe("");
    expect(flow.isReasonValid.value).toBe(false);
}

describe("useRejectWithReason", () => {
    it("discards a draft when the modal closes and opens cleanly for another item", () => {
        const flow = useRejectWithReason();
        expectClosed(flow);

        flow.openRejectModal(item);
        expect(flow.showRejectModal.value).toBe(true);
        expect(flow.rejectingItem.value).toEqual(item);
        flow.rejectReason.value = validReason;
        flow.closeRejectModal();
        expectClosed(flow);

        flow.openRejectModal({ id: 43 });
        expect(flow.showRejectModal.value).toBe(true);
        expect(flow.rejectingItem.value).toEqual({ id: 43 });
        expect(flow.rejectReason.value).toBe("");
    });

    it("does not submit without an item or with a reason below the trimmed minimum", async () => {
        const rejectFn = vi.fn();
        const flow = useRejectWithReason({ rejectFn });
        flow.rejectReason.value = validReason;
        await flow.confirmReject();

        flow.openRejectModal(item);
        for (const reason of ["", "          ", " 123456789 "]) {
            flow.rejectReason.value = reason;
            expect(flow.isReasonValid.value).toBe(false);
            await flow.confirmReject();
        }

        expect(flow.showRejectModal.value).toBe(true);
        expect(flow.processingReject.value).toBe(false);
        expect(rejectFn).not.toHaveBeenCalled();

        flow.rejectReason.value = " 1234567890 ";
        expect(flow.isReasonValid.value).toBe(true);
    });

    it("honors a custom minimum and submits the entered reason at the boundary", async () => {
        const rejectFn = vi.fn().mockResolvedValue(undefined);
        const flow = useRejectWithReason({ rejectFn, minLength: 3 });
        flow.openRejectModal(item);
        flow.rejectReason.value = " ab ";
        expect(flow.isReasonValid.value).toBe(false);
        flow.rejectReason.value = " abc ";
        expect(flow.isReasonValid.value).toBe(true);

        await flow.confirmReject();
        expect(rejectFn).toHaveBeenCalledExactlyOnceWith(item, " abc ");
        expectClosed(flow);
    });

    it("stays busy through submission and the success callback, then clears the form", async () => {
        const request = Promise.withResolvers();
        const refresh = Promise.withResolvers();
        const rejectFn = vi.fn(() => request.promise);
        const onSuccess = vi.fn(() => refresh.promise);
        const flow = useRejectWithReason({ rejectFn, onSuccess });
        flow.openRejectModal(item);
        flow.rejectReason.value = validReason;

        const submission = flow.confirmReject();
        expect(rejectFn).toHaveBeenCalledExactlyOnceWith(item, validReason);
        expect(flow.processingReject.value).toBe(true);
        expect(flow.showRejectModal.value).toBe(true);
        expect(onSuccess).not.toHaveBeenCalled();

        request.resolve();
        await request.promise;
        expectClosed(flow);
        expect(onSuccess).toHaveBeenCalledOnce();
        expect(flow.processingReject.value).toBe(true);

        refresh.resolve();
        await submission;
        expect(flow.processingReject.value).toBe(false);
    });

    it("keeps the reason available for retry when submission fails", async () => {
        const error = new Error("Could not reject item");
        const rejectFn = vi.fn().mockRejectedValueOnce(error).mockResolvedValueOnce(undefined);
        const onSuccess = vi.fn();
        const flow = useRejectWithReason({ rejectFn, onSuccess });
        flow.openRejectModal(item);
        flow.rejectReason.value = validReason;

        await expect(flow.confirmReject()).rejects.toBe(error);
        expect(flow.processingReject.value).toBe(false);
        expect(flow.showRejectModal.value).toBe(true);
        expect(flow.rejectingItem.value).toEqual(item);
        expect(flow.rejectReason.value).toBe(validReason);
        expect(onSuccess).not.toHaveBeenCalled();

        await flow.confirmReject();
        expect(onSuccess).toHaveBeenCalledOnce();
        expectClosed(flow);
    });
});
