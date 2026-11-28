import { test, expect } from "./support/fixtures";
import { loginAsRole, type RoleName } from "./helpers/auth";
import { captureEvidence } from "./helpers/evidence";

const phase = process.env.DASHBOARD_SCREENSHOT_PHASE ?? "after";
const dashboardRoles: RoleName[] = ["hr", "employee", "manager"];
const viewports = [
    { name: "desktop", width: 1280, height: 900 },
    { name: "mobile", width: 390, height: 844 },
];

test.describe.serial("Dashboard hierarchy by role and viewport", () => {
    test.setTimeout(90_000);

    for (const role of dashboardRoles) {
        for (const viewport of viewports) {
            test(`${role} dashboard hierarchy at ${viewport.name}`, async ({ browser }) => {
                const context = await browser.newContext({
                    viewport: { width: viewport.width, height: viewport.height },
                });
                const page = await context.newPage();
                await loginAsRole(page, role);
                await expect(page.locator("main")).toBeVisible();

                if (phase === "before") {
                    if (role === "hr") {
                        await expect(page.getByText("Our Employees", { exact: true })).toBeVisible();
                        await expect(page.getByText("Quick Actions", { exact: true }).first()).toBeVisible();
                    } else if (role === "employee") {
                        await expect(page.getByRole("heading", { name: /Welcome back/ })).toBeVisible();
                        await expect(page.getByText("Quick Actions").first()).toBeVisible();
                    } else {
                        await expect(page.getByText("Team Pulse").first()).toBeVisible();
                        await expect(page.getByRole("heading", { name: /Welcome back/ })).toBeVisible();
                    }
                } else if (role === "hr") {
                    await expect(page.getByRole("heading", { name: "Performance follow-up" })).toBeVisible();
                    await expect(page.getByText("Our Employees").first()).toBeVisible();
                    await expect(page.getByText("Quick Actions")).toHaveCount(0);
                } else if (role === "employee") {
                    await expect(page.getByRole("heading", { name: /Welcome back/ })).toBeVisible();
                    await expect(page.getByRole("heading", { name: "Your attendance and leave" })).toBeVisible();
                    await expect(page.getByRole("heading", { name: "Quick Actions" })).toHaveCount(0);
                    await expect(page.getByText("Attendance Rate").first()).toBeVisible();
                    await expect(page.locator('[data-action-id="clock-in-out"]')).toHaveCount(0);
                    await expect(page.locator('[data-action-id="request-leave"]')).toBeVisible();
                } else {
                    const teamPulse = page.getByText("Team Pulse").first();
                    const welcome = page.getByRole("heading", { name: /Welcome back/ });
                    await expect(teamPulse).toBeVisible();
                    await expect(welcome).toBeVisible();
                    const pulseBox = await teamPulse.boundingBox();
                    const welcomeBox = await welcome.boundingBox();
                    expect(pulseBox).not.toBeNull();
                    expect(welcomeBox).not.toBeNull();
                    expect(pulseBox!.y).toBeLessThan(welcomeBox!.y);
                    await expect(page.getByRole("heading", { name: "Performance follow-up" })).toHaveCount(0);
                }

                const screenshotPrefix = phase === "before" ? "before" : "after";
                await captureEvidence(page, `${screenshotPrefix}-dashboard-${role}-${viewport.name}.png`);
                await context.close();
            });
        }
    }
});
