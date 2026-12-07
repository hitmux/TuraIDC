import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const guards = readFileSync(
  new URL("../src/app/router/guards.ts", import.meta.url),
  "utf8",
);
const layout = readFileSync(
  new URL("../src/layout/WebsiteLayout.vue", import.meta.url),
  "utf8",
);

assert.match(guards, /import \{ ensureClientSession \} from "@\/app\/runtime\/session"/);
assert.match(guards, /delete query\._token;/);
assert.match(guards, /replace:\s*true/);
assert.doesNotMatch(guards, /setToken\(/);
assert.doesNotMatch(guards, /setClientToken\(/);
assert.match(layout, /不再从 query _token 接收或持久化 Bearer/);

console.log("router guard URL token tests passed");
