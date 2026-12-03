import { defineConfig } from "@playwright/test";
import { normalE2ETarget } from "./e2e/target.mjs";

const { frontendBaseUrl, apiBaseUrl } = normalE2ETarget();
const { hostname, port } = new URL(frontendBaseUrl);

export default defineConfig({
    testDir: "./e2e",
    globalSetup: "./e2e/global-setup.ts",
    fullyParallel: false,
    workers: 1,
    retries: process.env.CI ? 1 : 0,
    timeout: 60_000,
    expect: {
        timeout: 10_000,
    },
    reporter: [
        ["list"],
        ["html", { open: "never", outputFolder: "playwright-report" }],
        ["junit", { outputFile: "test-results/junit-results.xml" }],
    ],
    use: {
        baseURL: frontendBaseUrl,
        headless: false,
        trace: "retain-on-failure",
        screenshot: "only-on-failure",
        video: "retain-on-failure",
        actionTimeout: 15_000,
        navigationTimeout: 30_000,
    },
    webServer: {
        command: `bun run dev --host ${hostname} --port ${port} --strictPort`,
        env: { VITE_API_BASE_URL: apiBaseUrl },
        url: frontendBaseUrl,
        reuseExistingServer: false,
        timeout: 120_000,
    },
});
