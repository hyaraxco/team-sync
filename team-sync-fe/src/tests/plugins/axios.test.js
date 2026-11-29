import { afterEach, describe, expect, it, vi } from "vitest";
import { createAxiosInstance, resolveApiBaseUrl } from "@/plugins/axios";

afterEach(() => {
    vi.restoreAllMocks();
});

describe("resolveApiBaseUrl", () => {
    it("returns trimmed VITE_API_BASE_URL when configured in production", () => {
        expect(resolveApiBaseUrl({ PROD: true, VITE_API_BASE_URL: "  https://api.example.com/v1  " })).toBe(
            "https://api.example.com/v1",
        );
    });

    it("returns undefined instead of localhost when VITE_API_BASE_URL is missing or blank in production", () => {
        expect(resolveApiBaseUrl({ PROD: true })).toBeUndefined();
        expect(resolveApiBaseUrl({ PROD: true, VITE_API_BASE_URL: "" })).toBeUndefined();
        expect(resolveApiBaseUrl({ PROD: true, VITE_API_BASE_URL: "   " })).toBeUndefined();
    });

    it("falls back to localhost in non-production when VITE_API_BASE_URL is missing or blank", () => {
        expect(resolveApiBaseUrl({ PROD: false })).toBe("http://localhost:8000/api/v1");
        expect(resolveApiBaseUrl({ PROD: false, VITE_API_BASE_URL: "   " })).toBe("http://localhost:8000/api/v1");
    });
});

describe("createAxiosInstance", () => {
    it("does not target localhost and rejects requests when VITE_API_BASE_URL is missing or whitespace in production", async () => {
        const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});

        for (const env of [{ PROD: true }, { PROD: true, VITE_API_BASE_URL: "   " }]) {
            const adapter = vi.fn();
            const instance = createAxiosInstance(env);

            expect(instance.defaults.baseURL).toBeUndefined();
            await expect(instance.get("/health", { adapter })).rejects.toThrow(
                "Missing VITE_API_BASE_URL in production configuration.",
            );
            expect(adapter).not.toHaveBeenCalled();
        }

        expect(errorSpy).toHaveBeenCalledTimes(2);
    });

    it("uses configured VITE_API_BASE_URL in production", async () => {
        const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
        const adapter = vi.fn(async (config) => ({ data: { ok: true }, status: 200, statusText: "OK", headers: {}, config }));
        const instance = createAxiosInstance({ PROD: true, VITE_API_BASE_URL: "https://api.example.com/v1" });

        expect(instance.defaults.baseURL).toBe("https://api.example.com/v1");
        await expect(instance.get("/health", { adapter })).resolves.toMatchObject({ status: 200 });
        expect(adapter).toHaveBeenCalledOnce();
        expect(errorSpy).not.toHaveBeenCalled();
    });

    it("falls back to localhost in non-production when VITE_API_BASE_URL is missing", async () => {
        const adapter = vi.fn(async (config) => ({ data: { ok: true }, status: 200, statusText: "OK", headers: {}, config }));
        const instance = createAxiosInstance({ PROD: false });

        expect(instance.defaults.baseURL).toBe("http://localhost:8000/api/v1");
        await expect(instance.get("/health", { adapter })).resolves.toMatchObject({ status: 200 });
        expect(adapter).toHaveBeenCalledOnce();
    });
});
