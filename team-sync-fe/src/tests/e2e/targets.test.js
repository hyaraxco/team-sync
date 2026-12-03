// @vitest-environment node
import { afterEach, beforeEach, expect, it, vi } from "vitest";

vi.mock("@playwright/test", () => ({ defineConfig: (config) => config }));
vi.mock("../../../e2e/compose.mjs", () => ({ verifyIsolatedBackend: vi.fn() }));

import globalSetup from "../../../e2e/global-setup";
import { verifyIsolatedBackend } from "../../../e2e/compose.mjs";

beforeEach(() => {
    vi.resetModules();
    verifyIsolatedBackend.mockReset();
    for (const name of ["VITE_API_BASE_URL", "E2E_FE_BASE_URL", "E2E_BE_DIR", "E2E_BE_COMPOSE_CMD", "E2E_LANE"]) {
        vi.stubEnv(name, undefined);
    }
});

afterEach(() => {
    vi.unstubAllEnvs();
    vi.unstubAllGlobals();
});

it("owns port 4173 and gives Vite and the backend health probe the same isolated API origin", async () => {
    const { default: config } = await import("../../../playwright.config");
    expect(config.use.baseURL).toBe("http://127.0.0.1:4173");
    expect(config.webServer).toMatchObject({
        command: "bun run dev --host 127.0.0.1 --port 4173 --strictPort",
        env: { VITE_API_BASE_URL: "http://127.0.0.1:8002/api/v1" },
        url: config.use.baseURL,
        reuseExistingServer: false,
    });
    const fetch = vi.fn().mockResolvedValue({ ok: true });
    vi.stubGlobal("fetch", fetch);
    await globalSetup();
    expect(verifyIsolatedBackend).toHaveBeenCalledWith(expect.objectContaining({
        apiBaseUrl: config.webServer.env.VITE_API_BASE_URL,
    }));
    expect(verifyIsolatedBackend.mock.invocationCallOrder[0]).toBeLessThan(fetch.mock.invocationCallOrder[0]);
    expect(fetch).toHaveBeenCalledExactlyOnceWith("http://127.0.0.1:8002/up", expect.objectContaining({ redirect: "error" }));
});

it.each([
    ["VITE_API_BASE_URL", "http://127.0.0.1:8000/api/v1"],
    ["VITE_API_BASE_URL", "http://127.0.0.1:8001/api/v1"],
    ["VITE_API_BASE_URL", "https://persistent.invalid/api/v1"],
    ["E2E_FE_BASE_URL", "http://127.0.0.1:5173"],
    ["E2E_LANE", "sandbox"],
])("refuses normal Playwright config for %s=%s", async (name, value) => {
    vi.stubEnv(name, value);
    await expect(import("../../../playwright.config")).rejects.toThrow(/Refusing/);
});

it("does not treat a healthy port as proof of isolation", async () => {
    const fetch = vi.fn();
    vi.stubGlobal("fetch", fetch);
    verifyIsolatedBackend.mockImplementationOnce(() => { throw new Error("Unapproved Compose mapping"); });
    await expect(globalSetup()).rejects.toThrow("Unapproved Compose mapping");
    expect(fetch).not.toHaveBeenCalled();
});
