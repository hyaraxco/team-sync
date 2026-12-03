import { test, expect } from "./support/fixtures";
import { loginAsRole } from "./helpers/auth";
import { drainQueue } from "./helpers/backend";
import { captureEvidence } from "./helpers/evidence";

let payrollIdForJourney: string | null = null;

const todayDate = () => new Date().toISOString().slice(0, 10);

const thisMonth = () => {
  const date = new Date();
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  return `${year}-${month}`;
};

const previousMonth = () => {
  const date = new Date();
  date.setMonth(date.getMonth() - 1);
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  return `${year}-${month}`;
};

const isExpectedWaitFailure = (error: unknown) => {
  if (!(error instanceof Error)) {
    return false;
  }

  return /Timed out|Timeout|expect\.poll|toBeVisible/.test(error.message);
};

const extractPayrollIdFromPendingRow = async (page: Parameters<typeof captureEvidence>[0]) => {
  const pendingRow = page.locator('[data-testid^="payroll-row-"]').filter({
    hasText: /pending/i,
  });
  const pendingRowCount = await pendingRow.count();

  if (pendingRowCount === 0) {
    throw new Error(
      "No pending payroll row found for E2E finance journey. Check the fixture setup for your E2E lane in e2e/README.md."
    );
  }

  const pendingDetailButton = pendingRow
    .first()
    .locator('[data-testid^="payroll-detail-btn-"]')
    .first();
  await expect(pendingDetailButton).toBeVisible({ timeout: 15_000 });
  const testId = await pendingDetailButton.getAttribute("data-testid");

  if (!testId) {
    throw new Error("Failed to resolve payroll id from pending payroll detail button.");
  }

  return testId.replace("payroll-detail-btn-", "");
};

const expectRedirectToDashboard = async (page: Parameters<typeof captureEvidence>[0], path: string) => {
  await page.goto(path);
  await expect(page).toHaveURL(/\/admin\/dashboard$/);
};

test.describe.serial("Payroll role journey (Bun + Docker BE)", () => {
  test.setTimeout(240_000);

  test("manager is denied payroll admin access", async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();

    await loginAsRole(page, "manager");
    await expect(page.getByTestId("sidebar-section-personal")).toBeVisible();
    await expect(page.getByRole("link", { name: "My Profile" })).toBeVisible();
    await expect(page.getByRole("link", { name: "My Attendance" })).toBeVisible();
    await expect(page.getByRole("link", { name: "My Payroll" })).toBeVisible();
    await page.goto("/admin/payroll");
    await expect(page).toHaveURL(/\/admin\/dashboard$/);
    await expect(page.getByRole("link", { name: "Payroll", exact: true })).toHaveCount(0);
    await expect(page.getByText("Process Payroll")).toHaveCount(0);
    await expect(page.getByText("Request Leave")).toBeVisible();
    await page.goto("/admin/my-profile");
    await expect(page).toHaveURL(/\/admin\/my-profile$/);
    await page.goto("/admin/attendance/my-attendances");
    await expect(page).toHaveURL(/\/admin\/attendance\/my-attendances$/);
    await page.goto("/admin/my-payroll");
    await expect(page).toHaveURL(/\/admin\/my-payroll$/);
    await expect(
      page.locator("main").getByRole("heading", { name: "My Payroll" })
    ).toBeVisible();

    await captureEvidence(page, "manager-deny-payroll.png");
    await context.close();
  });

  test("finance creates payroll draft for current month (pending)", async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();

    await loginAsRole(page, "finance");
    await expect(page.getByTestId("sidebar-section-personal")).toBeVisible();
    await page.goto("/admin/payroll/create");
    await expect(page).toHaveURL(/\/admin\/payroll\/create$/);
    await expect(page.getByTestId("payroll-create-month")).toHaveAttribute(
      "max",
      thisMonth()
    );

    const monthInput = page.getByTestId("payroll-create-month");
    const submitButton = page.getByTestId("payroll-create-submit");

    const canGenerateForMonth = async (month: string) => {
      await monthInput.fill(month);

      // Readiness resolves asynchronously after the month changes and the submit
      // button stays disabled until it does. Wait for it to become enabled; a
      // timeout means this month cannot be generated, which is a supported state.
      try {
        await expect(submitButton).toBeEnabled({ timeout: 15_000 });
        return true;
      } catch (error) {
        if (!isExpectedWaitFailure(error)) {
          throw error;
        }

        return false;
      }
    };

    const canGenerateCurrentMonth = await canGenerateForMonth(thisMonth());
    const canGeneratePreviousMonth = canGenerateCurrentMonth
      ? false
      : await canGenerateForMonth(previousMonth());

    if (canGenerateCurrentMonth || canGeneratePreviousMonth) {
      // A successful generation path MUST issue the POST. Wait for it without a
      // catch: if no request fires, this fails the test instead of passing
      // silently, which is what a nullable catch (`.catch(() => null)`) did.
      const generateRequest = page.waitForRequest(
        (req) => req.url().includes("/payrolls/generate") && req.method() === "POST",
        { timeout: 20_000 }
      );

      await submitButton.click();
      await generateRequest;
      await expect(page).toHaveURL(/\/admin\/payroll$/);
      await expect(
        page.locator("text=/processed in the background|being processed|successfully generated/i").first()
      ).toBeVisible({
        timeout: 15_000,
      });
      drainQueue();

      // Poll-reload until payroll row appears (queue job may take time)
      let rowVisible = false;
      for (let attempt = 0; attempt < 8; attempt++) {
        await page.waitForTimeout(2_000);
        await page.reload();
        try {
          await expect(page.locator('[data-testid^="payroll-row-"]').first()).toBeVisible({
            timeout: 5_000,
          });
          rowVisible = true;
          break;
        } catch (error) {
          if (!isExpectedWaitFailure(error)) {
            throw error;
          }

          drainQueue(3);
        }
      }

      if (!rowVisible) {
        await page.reload();
      }
    } else {
      // Neither month could be generated: readiness blocks both. Assert the
      // explicit denial instead of silently falling through, so a broken
      // readiness gate cannot hide behind the skip.
      const denial = page.getByText(/Payroll not ready|belum siap|cannot be generated/i).first();
      const denialVisible = await denial.isVisible().catch(() => false);

      if (!denialVisible) {
        // No visible denial either: fail with the reason the month was rejected.
        throw new Error(
          `Payroll generation was unavailable for ${thisMonth()} and ${previousMonth()}, ` +
            "and no readiness denial message was shown. A disabled submit button " +
            "with no explanation means the readiness gate failed to report why."
        );
      }

      await page.goto("/admin/payroll");
    }

    await expect(page.locator('[data-testid^="payroll-row-"]').first()).toBeVisible({
      timeout: 15_000,
    });

    payrollIdForJourney = await extractPayrollIdFromPendingRow(page);

    await page.goto(`/admin/payroll/${payrollIdForJourney}`);
    await expect(page).toHaveURL(
      new RegExp(`/admin/payroll/${payrollIdForJourney}$`)
    );
    // Finance has full payroll access — sees full detail view with stats
    await expect(page.getByText("Total Staff Members")).toBeVisible();
    // Payroll is pending — Mark as Paid not yet available (needs approval first)
    await expect(page.getByText("Mark as Paid")).toHaveCount(0);

    await page.goto("/admin/payroll/create");
    await expect(page).toHaveURL(/\/admin\/payroll\/create$/);
    await monthInput.fill(thisMonth());
    const resolvedMonth = await monthInput.inputValue();

    if (resolvedMonth === thisMonth()) {
      await expect(submitButton).toBeDisabled();
    } else {
      expect(resolvedMonth).not.toBe(thisMonth());
      await expect(submitButton).toBeEnabled();
    }

    await captureEvidence(page, "finance-pending-created.png");
    await context.close();
  });

  test("finance reviews, approves, then marks payroll as paid", async ({
    browser,
  }) => {
    if (!payrollIdForJourney) {
      throw new Error("Payroll id is missing from finance create step.");
    }

    const context = await browser.newContext();
    const page = await context.newPage();

    await loginAsRole(page, "finance");
    await expect(page.getByTestId("sidebar-section-personal")).toBeVisible();
    await expect(page.getByText("Total Payroll Cost")).toBeVisible();

    // Finance CAN access payroll/create (owns payroll operations)
    await page.goto("/admin/payroll/create");
    await expect(page).toHaveURL(/\/admin\/payroll\/create$/);
    // Finance has staff-level project visibility (project-menu + project-list),
    // so the list is allowed; teams and attendance admin remain denied.
    await expectRedirectToDashboard(page, "/admin/teams");
    await page.goto("/admin/projects");
    await expect(page).toHaveURL(/\/admin\/projects$/);
    await page.goto("/admin/my-payroll");
    await expect(page).toHaveURL(/\/admin\/my-payroll$/);
    await expect(
      page.locator("main").getByRole("heading", { name: "My Payroll" })
    ).toBeVisible();

    await page.goto("/admin/payroll");
    await page.getByTestId("payroll-settings-link").click();
    await expect(page).toHaveURL(/\/admin\/payroll\/settings$/);
    // Scope to main: the shell header renders its own "Payroll Settings" <h1>
    // (data-testid page-title), so an unscoped heading locator matches two.
    await expect(page.locator("main").getByRole("heading", { name: "Payroll Settings", exact: true })).toBeVisible();
    await page.getByTestId("payroll-settings-back").click();
    await expect(page).toHaveURL(/\/admin\/payroll$/);

    await page.goto(`/admin/payroll/${payrollIdForJourney}`);
    await expect(page).toHaveURL(
      new RegExp(`/admin/payroll/${payrollIdForJourney}$`)
    );
    await expect(page.getByTestId("payroll-export-excel")).toBeVisible();
    await expect(page.getByTestId("payroll-approve")).toBeVisible();
    await expect(page.getByTestId("payroll-mark-as-paid")).toHaveCount(0);
    await expect(page.getByText("Total Staff Members")).toBeVisible();
    await page.getByTestId("tab-activity").click();
    await expect(
      page.getByRole("heading", { name: "Payroll Activity" })
    ).toBeVisible();

    await page.goto("/admin/payroll");
    await page.getByTestId("payroll-export-report-open").click();
    await page.getByTestId("payroll-report-type").selectOption("detail");
    await page.getByTestId("payroll-report-status").selectOption("pending");
    const reportDownloadPromise = page.waitForEvent("download");
    await page.getByTestId("payroll-report-submit").click();
    const reportDownload = await reportDownloadPromise;
    expect(reportDownload.suggestedFilename()).toContain("Detail");

    const exportPromise = page.waitForEvent("download");
    await page.goto(`/admin/payroll/${payrollIdForJourney}`);
    await page.getByTestId("payroll-export-excel").click();
    const exportDownload = await exportPromise;
    expect(exportDownload.suggestedFilename().toLowerCase()).toContain("payroll");

    await page.getByTestId("payroll-approve").click();
    await page.getByTestId("payroll-confirm-approve").click();
    await expect(
      page
        .getByText("Review is complete. Finance can now mark this payroll as paid.")
    ).toBeVisible({ timeout: 20_000 });
    await expect(page.getByTestId("payroll-mark-as-paid")).toBeVisible({
      timeout: 20_000,
    });

    await page.getByTestId("payroll-mark-as-paid").click();
    await page.getByTestId("payroll-payment-date").fill(todayDate());
    await page.getByTestId("payroll-confirm-mark-as-paid").click();

    await expect(page.getByTestId("payroll-mark-as-paid")).toHaveCount(0, {
      timeout: 20_000,
    });
    await expect(page.getByTestId("payroll-auto-notification-info")).toBeVisible();
    await expect(page.getByTestId("payroll-resend-notifications")).toBeVisible();
    await page.getByTestId("payroll-resend-notifications").click();
    await page.getByTestId("payroll-confirm-resend-notifications").click();
    await page.getByTestId("tab-activity").click();
    await expect(
      page
        .getByTestId("payroll-activity-list")
        .getByText("Payroll approved for payment")
    ).toBeVisible({ timeout: 15_000 });
    await expect(
      page
        .getByTestId("payroll-activity-list")
        .getByText("Payroll marked as paid")
    ).toBeVisible({ timeout: 15_000 });
    await expect(
      page
        .getByTestId("payroll-activity-list")
        .getByText("Payroll notifications resent")
    ).toBeVisible({ timeout: 15_000 });

    await page.goto("/admin/payroll");
    await expect(page.locator("text=/paid/i").first()).toBeVisible({
      timeout: 15_000,
    });

    await captureEvidence(page, "finance-paid.png");
    await context.close();
  });

  test("employee accesses My Payroll and is denied payroll admin routes", async ({
    browser,
  }) => {
    const context = await browser.newContext({
      acceptDownloads: true,
    });
    const page = await context.newPage();

    await loginAsRole(page, "employee");
    await expect(page.getByTestId("sidebar-section-personal")).toBeVisible();

    await page.goto("/admin/my-payroll");
    await expect(page).toHaveURL(/\/admin\/my-payroll$/);
    await expect(page.locator('[data-testid^="my-payroll-card-"]').first()).toBeVisible({
      timeout: 15_000,
    });

    await page.locator('[data-testid^="my-payroll-view-"]').first().click();
    await expect(page).toHaveURL(/\/admin\/my-payroll\/\d+$/);
    await expect(page.locator("text=NET SALARY")).toBeVisible();

    const downloadPromise = page.waitForEvent("download");
    await page.getByTestId("payslip-detail-download").click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toContain("payslip");

    await expectRedirectToDashboard(page, "/admin/payroll");
    await expectRedirectToDashboard(page, "/admin/payroll/create");
    await expectRedirectToDashboard(page, "/admin/attendances");
    await expectRedirectToDashboard(page, "/admin/staff-members");
    await expectRedirectToDashboard(page, "/admin/teams");

    await captureEvidence(page, "employee-my-payroll.png");
    await context.close();
  });
});
