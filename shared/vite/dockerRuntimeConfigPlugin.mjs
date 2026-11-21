/** Docker 构建从入口页读取地址，Vite 开发及源码部署继续使用构建时环境。 */
export function createDockerRuntimeConfigPlugin(apiTemplate) {
  if (process.env.TURAIDC_DOCKER_FRONTENDS !== "1") {
    return null;
  }

  if (!apiTemplate) {
    throw new Error("Docker 前端构建缺少 API 模板地址");
  }

  const runtime = "globalThis.__TURAIDC_DOCKER_CONFIG__";
  return {
    name: "turaidc-docker-runtime-config",
    apply: "build",
    config() {
      return {
        // 入口页在容器启动时设置 base。JS 和 CSS 的内部资源相对于各自文件解析。
        base: "./",
        define: {
          "import.meta.env.VITE_API_BASE_URL": `${runtime}.apiBase`,
          "import.meta.env.VITE_PUBLIC_SITE_URL": `${runtime}.websiteUrl`,
          "import.meta.env.VITE_CONSOLE_SITE_URL": `${runtime}.consoleUrl`,
          "import.meta.env.VITE_SESSION_COOKIE_DOMAIN": `${runtime}.cookieDomain`,
          "import.meta.env.VITE_BASE_URL": `${runtime}.base`,
        },
      };
    },
    transformIndexHtml: {
      order: "post",
      handler(html) {
        const csp = /<meta\s+http-equiv="Content-Security-Policy"[^>]*>/;
        if (!csp.test(html)) {
          throw new Error("前端入口页缺少 CSP，无法生成 Docker 模板");
        }

        // Vite 也会把 define 用于 HTML 的 %VITE_API_BASE_URL%，恢复为启动时替换的模板地址。
        return html.replaceAll(`${runtime}.apiBase`, apiTemplate).replace(
          csp,
          (tag) => `${tag}
    <base href="__TURAIDC_DOCKER_BASE__" />
    <script>globalThis.__TURAIDC_DOCKER_CONFIG__ = Object.freeze(__TURAIDC_DOCKER_JSON__);</script>`,
        );
      },
    },
  };
}
