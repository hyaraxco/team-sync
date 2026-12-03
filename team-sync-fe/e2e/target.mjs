import { join } from "node:path";
import { fileURLToPath } from "node:url";

const backendDir = fileURLToPath(new URL("../../team-sync-be", import.meta.url));
const frontendBaseUrl = "http://127.0.0.1:4173";
const normalApiBaseUrl = "http://127.0.0.1:8002/api/v1";
const sandboxApiBaseUrl = "http://127.0.0.1:8000/api/v1";

function validateUrls(apiBaseUrl) {
  for (const [name, expected] of Object.entries({
    VITE_API_BASE_URL: apiBaseUrl,
    E2E_FE_BASE_URL: frontendBaseUrl,
  })) {
    if (process.env[name] !== undefined && process.env[name] !== expected) {
      throw new Error(`Refusing E2E target: ${name} must be ${expected}.`);
    }
  }
}

export function normalE2ETarget() {
  validateUrls(normalApiBaseUrl);
  for (const name of ["E2E_LANE", "E2E_BE_DIR", "E2E_BE_COMPOSE_CMD"]) {
    if (process.env[name] !== undefined) {
      throw new Error(`Refusing normal E2E target: unset ${name}.`);
    }
  }
  return {
    lane: "compose",
    apiBaseUrl: normalApiBaseUrl,
    frontendBaseUrl,
    backendDir,
    composeFile: join(backendDir, "e2e/docker-compose.e2e.yml"),
    project: "teamsync-e2e-reset",
  };
}

export function sandboxE2ETarget() {
  if (process.env.E2E_BE_DIR !== undefined || process.env.E2E_BE_COMPOSE_CMD !== undefined) {
    throw new Error("Refusing sandbox E2E target: backend overrides are not supported.");
  }
  validateUrls(sandboxApiBaseUrl);
  if (backendDir !== "/source/team-sync-be" ||
      process.env.APP_ENV !== "testing" ||
      process.env.DB_CONNECTION !== "sqlite" ||
      process.env.DB_URL ||
      process.env.DB_DATABASE !== "/scratch/database.sqlite" ||
      process.env.QUEUE_CONNECTION !== "sync") {
    throw new Error("Refusing sandbox E2E target: run the guarded SQLite roles sandbox.");
  }
  return {
    lane: "sandbox",
    apiBaseUrl: sandboxApiBaseUrl,
    frontendBaseUrl,
    backendDir,
    queueAdapter: "/source/scripts/sandbox/backend-exec.sh",
  };
}

export function e2eTarget() {
  return process.env.E2E_LANE === "sandbox" ? sandboxE2ETarget() : normalE2ETarget();
}
