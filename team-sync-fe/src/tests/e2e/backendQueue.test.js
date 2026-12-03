// @vitest-environment node
import { fileURLToPath } from "node:url";
import { afterEach, beforeEach, expect, it, vi } from "vitest";

const { execFileSync, workspace } = vi.hoisted(() => ({ execFileSync: vi.fn(), workspace: { sandbox: false } }));
vi.mock("node:child_process", () => ({ execFileSync }));
vi.mock("node:url", async (load) => {
    const actual = await load();
    return {
        ...actual,
        fileURLToPath(url) {
            const path = actual.fileURLToPath(url);
            return workspace.sandbox && path.endsWith("/team-sync-be") ? "/source/team-sync-be" : path;
        },
    };
});
import { drainQueue } from "../../../e2e/helpers/backend";

const backendDir = fileURLToPath(new URL("../../../../team-sync-be", import.meta.url));
const composeFile = `${backendDir}/e2e/docker-compose.e2e.yml`;
const pinned = ["compose", "--env-file", "/dev/null", "-p", "teamsync-e2e-reset", "-f", composeFile];
const work = [...pinned, "exec", "-T", "web", "php", "artisan", "queue:work", "--once",
    "--queue=default,meetings", "--tries=1", "--timeout=600", "--stop-when-empty"];
const configCheck = [...pinned, "exec", "-T", "web", "php", "e2e/assert-isolated-config.php"];

beforeEach(() => {
    for (const name of ["E2E_LANE", "E2E_BE_DIR", "E2E_BE_COMPOSE_CMD", "E2E_QUEUE_NAMES",
        "VITE_API_BASE_URL", "E2E_FE_BASE_URL", "DOCKER_HOST", "DOCKER_CONTEXT", "APP_ENV"]) {
        vi.stubEnv(name, undefined);
    }
    vi.stubEnv("DOCKER_HOST", "unix:///fake.sock");
    execFileSync.mockReset();
    execFileSync.mockImplementation((bin, args) => {
        if (bin === "bash") return "";
        if (args[0] === "inspect") return `${composeFile}\nweb-hash\n`;
        switch (args[pinned.length]) {
            case "ps": return "container-id\n";
            case "config": return "web web-hash\n";
            case "port": return "127.0.0.1:8002\n";
            default: return "";
        }
    });
});

afterEach(() => {
    workspace.sandbox = false;
    vi.unstubAllEnvs();
});

it("checks the bound Compose worker and effective config before draining jobs", () => {
    drainQueue(2);
    const calls = execFileSync.mock.calls.map(([bin, args]) => [bin, args]);
    expect(calls).toEqual([
        ["bash", [`${backendDir}/scripts/e2e-prepare-be-guard.sh`, composeFile]],
        ["docker", [...pinned, "ps", "--status", "running", "--quiet", "web"]],
        ["docker", [...pinned, "config", "--hash", "web"]],
        ["docker", ["inspect", "--format", expect.stringContaining("com.docker.compose.project.config_files"), "container-id"]],
        ["docker", [...pinned, "port", "web", "80"]],
        ["docker", configCheck],
        ["docker", work],
        ["docker", work],
    ]);
});

it.each(["", new Error("Compose unavailable")])("runs no worker without a running isolated container: %s", (probe) => {
    execFileSync.mockReturnValueOnce("").mockImplementationOnce(() => {
        if (probe instanceof Error) throw probe;
        return probe;
    });
    expect(() => drainQueue(1)).toThrow(probe instanceof Error ? probe : /not running/);
    expect(execFileSync).toHaveBeenCalledTimes(2);
});

it.each([
    ["guard", "guard rejected"],
    ["checkout", "different checkout"],
    ["stale", "configuration is stale"],
    ["port", "must publish"],
    ["config", "unsafe Meilisearch target"],
    ["worker", "Worker failed"],
])("propagates %s failure without switching backends", (stage, message) => {
    const command = execFileSync.getMockImplementation();
    execFileSync.mockImplementation((bin, args) => {
        if (stage === "guard" && bin === "bash") throw new Error(message);
        if (stage === "checkout" && args[0] === "inspect") return "/another/checkout.yml\nweb-hash\n";
        if (stage === "stale" && args[0] === "inspect") return `${composeFile}\nstale-hash\n`;
        if (stage === "port" && args[pinned.length] === "port") return "127.0.0.1:8001\n";
        if (stage === "config" && args.includes("e2e/assert-isolated-config.php")) throw new Error(message);
        if (stage === "worker" && args.includes("queue:work")) throw new Error(message);
        return command(bin, args);
    });
    expect(() => drainQueue(2)).toThrow(message);
    const attemptedWorkers = execFileSync.mock.calls.filter(([, args]) => args.includes("queue:work"));
    expect(attemptedWorkers).toHaveLength(stage === "worker" ? 1 : 0);
    if (stage === "worker") expect(attemptedWorkers[0].slice(0, 2)).toEqual(["docker", work]);
});

it.each(["E2E_BE_COMPOSE_CMD", "E2E_BE_DIR", "VITE_API_BASE_URL", "E2E_LANE"])("refuses %s overrides before commands", (name) => {
    const invalid = { E2E_BE_COMPOSE_CMD: "php", E2E_BE_DIR: "/source/team-sync-be",
        VITE_API_BASE_URL: "http://127.0.0.1:8000/api/v1", E2E_LANE: "sandbox" };
    vi.stubEnv(name, invalid[name]);
    expect(() => drainQueue()).toThrow(/Refusing/);
    expect(execFileSync).not.toHaveBeenCalled();
});

it("uses only the workspace sandbox adapter for the SQLite lane", async () => {
    workspace.sandbox = true;
    vi.resetModules();
    vi.stubEnv("E2E_LANE", "sandbox");
    vi.stubEnv("APP_ENV", "testing");
    vi.stubEnv("DB_CONNECTION", "sqlite");
    vi.stubEnv("DB_URL", undefined);
    vi.stubEnv("DB_DATABASE", "/scratch/database.sqlite");
    vi.stubEnv("QUEUE_CONNECTION", "sync");

    const { e2eTarget } = await import("../../../e2e/target.mjs");
    const { drainQueue: drainSandboxQueue } = await import("../../../e2e/helpers/backend");
    expect(e2eTarget().apiBaseUrl).toBe("http://127.0.0.1:8000/api/v1");
    drainSandboxQueue(1);
    expect(execFileSync.mock.calls).toEqual([[
        "bash", ["/source/scripts/sandbox/backend-exec.sh", ...work.slice(pinned.length)],
        expect.objectContaining({ cwd: "/source/team-sync-be" }),
    ]]);

    execFileSync.mockClear();
    vi.stubEnv("DB_DATABASE", "/scratch/other.sqlite");
    expect(() => drainSandboxQueue(1)).toThrow(/guarded SQLite/);
    expect(execFileSync).not.toHaveBeenCalled();
});
