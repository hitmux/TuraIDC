import type { Plugin } from "vite";

export function createDockerRuntimeConfigPlugin(
  apiTemplate: string | undefined,
): Plugin | null;
