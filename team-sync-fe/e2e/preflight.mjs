import { normalE2ETarget } from "./target.mjs";
import { assertApprovedCompose, assertComposeCheckout, assertLocalDocker, runCompose, verifyIsolatedBackend } from "./compose.mjs";

try {
  const target = normalE2ETarget();
  switch (process.argv[2]) {
    case "--prepare": {
      assertApprovedCompose(target);
      assertLocalDocker();
      const containers = runCompose(target, ["ps", "--all", "--quiet"]).trim();
      for (const id of containers.split(/\s+/).filter(Boolean)) {
        assertComposeCheckout(target, id);
      }
      console.log(`${target.project}\n${target.backendDir}\n${target.composeFile}`);
      break;
    }
    case "--verify-running":
      verifyIsolatedBackend(target);
      break;
    default:
      assertApprovedCompose(target);
  }
} catch (error) {
  console.error(error.message);
  process.exitCode = 1;
}
