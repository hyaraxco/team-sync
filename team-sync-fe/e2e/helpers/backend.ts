import { execFileSync } from "node:child_process";
import { e2eTarget } from "../target.mjs";
import { runCompose, verifyIsolatedBackend } from "../compose.mjs";

export const drainQueue = (maxJobs = 10) => {
  const target = e2eTarget();
  if (target.lane === "compose") verifyIsolatedBackend(target);

  const args = [
    "exec", "-T", "web", "php", "artisan", "queue:work", "--once",
    `--queue=${process.env.E2E_QUEUE_NAMES ?? "default,meetings"}`,
    "--tries=1", "--timeout=600", "--stop-when-empty",
  ];
  const options = { stdio: "pipe" as const, timeout: 605_000 };
  for (let i = 0; i < maxJobs; i++) {
    if (target.lane === "sandbox") {
      execFileSync("bash", [target.queueAdapter, ...args], { cwd: target.backendDir, ...options });
    } else {
      runCompose(target, args, options);
    }
  }
};
