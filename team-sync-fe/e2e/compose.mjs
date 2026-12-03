import { execFileSync } from "node:child_process";
import { join } from "node:path";

export function runCompose(target, args, options = {}) {
  return execFileSync("docker", [
    "compose", "--env-file", "/dev/null", "-p", target.project, "-f", target.composeFile, ...args,
  ], { cwd: target.backendDir, encoding: "utf8", timeout: 15_000, ...options });
}

export function assertApprovedCompose(target) {
  execFileSync("bash", [join(target.backendDir, "scripts/e2e-prepare-be-guard.sh"), target.composeFile], {
    cwd: target.backendDir,
    stdio: "inherit",
    timeout: 15_000,
  });
}

export function assertLocalDocker() {
  const { DOCKER_CONTEXT: context, DOCKER_HOST: host } = process.env;
  const endpoint = (!context && host) || execFileSync("docker", [
    "context", "inspect", "--format", "{{.Endpoints.docker.Host}}", ...(context ? ["--", context] : []),
  ], { encoding: "utf8", timeout: 15_000 }).trim();
  if (!endpoint.startsWith("unix://")) {
    throw new Error("E2E Compose requires a local Docker Unix socket.");
  }
}

export function assertComposeCheckout(target, containerId, serviceHash) {
  const [file, hash] = execFileSync("docker", [
    "inspect", "--format", '{{index .Config.Labels "com.docker.compose.project.config_files"}}\n{{index .Config.Labels "com.docker.compose.config-hash"}}', containerId,
  ], { cwd: target.backendDir, encoding: "utf8", timeout: 15_000 }).trimEnd().split("\n");
  if (file !== target.composeFile) {
    throw new Error("E2E Compose container belongs to a different checkout or Compose file.");
  }
  if (serviceHash !== undefined && hash !== serviceHash) {
    throw new Error("E2E Compose web configuration is stale. Run `bun run e2e:prepare:be`.");
  }
}

export function verifyIsolatedBackend(target) {
  assertApprovedCompose(target);
  assertLocalDocker();
  const containerId = runCompose(target, ["ps", "--status", "running", "--quiet", "web"]).trim();
  if (!containerId) {
    throw new Error("E2E Compose web container is not running. Run `bun run e2e:prepare:be`.");
  }
  const [, serviceHash] = runCompose(target, ["config", "--hash", "web"]).trim().split(/\s+/);
  if (!serviceHash) throw new Error("Cannot verify the E2E Compose web configuration hash.");
  assertComposeCheckout(target, containerId, serviceHash);
  const expectedAddress = new URL(target.apiBaseUrl).host;
  if (runCompose(target, ["port", "web", "80"]).trim() !== expectedAddress) {
    throw new Error(`E2E Compose web must publish its API at ${expectedAddress}.`);
  }
  runCompose(target, ["exec", "-T", "web", "php", "e2e/assert-isolated-config.php"], { stdio: "inherit" });
}
