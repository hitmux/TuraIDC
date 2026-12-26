import assert from "node:assert/strict";
import test from "node:test";
import { JSDOM } from "jsdom";

import { injectSiteAnalyticsCode } from "../runtime/analytics.ts";

function setupDom(options = {}) {
  const dom = new JSDOM("<!DOCTYPE html><html><head></head><body></body></html>", {
    runScripts: "dangerously",
    url: "https://www.example.test/",
    ...options,
  });
  globalThis.window = dom.window;
  globalThis.document = dom.window.document;
  globalThis.HTMLElement = dom.window.HTMLElement;
  globalThis.HTMLScriptElement = dom.window.HTMLScriptElement;
  globalThis.Node = dom.window.Node;
  return dom;
}

function teardownDom() {
  delete globalThis.window;
  delete globalThis.document;
  delete globalThis.HTMLElement;
  delete globalThis.HTMLScriptElement;
  delete globalThis.Node;
}

test("empty or whitespace input is a no-op and does not insert marker", () => {
  const dom = setupDom();
  try {
    injectSiteAnalyticsCode("");
    injectSiteAnalyticsCode("   \n\t  ");
    assert.equal(dom.window.document.querySelector('meta[name="site-analytics"]'), null);
    assert.equal(dom.window.document.head.children.length, 0);
  } finally {
    teardownDom();
  }
});

test("executes inline script and deduplicates subsequent calls via marker", () => {
  const dom = setupDom();
  try {
    dom.window.__hits = 0;
    injectSiteAnalyticsCode("<script>window.__hits += 1;</script>");
    injectSiteAnalyticsCode("<script>window.__hits += 10;</script>");

    assert.equal(dom.window.__hits, 1);
    assert.equal(dom.window.document.querySelectorAll('meta[name="site-analytics"]').length, 1);
  } finally {
    teardownDom();
  }
});

test("serializes blocking external script before dependent inline script via load event", () => {
  const dom = setupDom();
  try {
    dom.window.__events = [];
    injectSiteAnalyticsCode(
      '<script src="https://hm.baidu.com/hm.js?demo"></script><script>window.__events.push("inline");</script>',
    );

    const scriptsBeforeLoad = Array.from(dom.window.document.head.querySelectorAll("script"));
    assert.equal(scriptsBeforeLoad.length, 1, "inline script should wait until external script loads");
    assert.equal(scriptsBeforeLoad[0].getAttribute("src"), "https://hm.baidu.com/hm.js?demo");
    assert.equal(scriptsBeforeLoad[0].async, false);
    assert.deepEqual(dom.window.__events, []);

    dom.window.__events.push("external-loaded");
    scriptsBeforeLoad[0].dispatchEvent(new dom.window.Event("load"));

    const scriptsAfterLoad = Array.from(dom.window.document.head.querySelectorAll("script"));
    assert.equal(scriptsAfterLoad.length, 2);
    assert.deepEqual(dom.window.__events, ["external-loaded", "inline"]);
  } finally {
    teardownDom();
  }
});

test("async/defer external scripts mount immediately without blocking subsequent inline scripts", () => {
  const dom = setupDom();
  try {
    dom.window.__asyncRan = false;
    injectSiteAnalyticsCode(
      '<script async src="https://www.googletagmanager.com/gtag/js?id=G-DEMO"></script><script>window.__asyncRan = true;</script>',
    );

    const scripts = Array.from(dom.window.document.head.querySelectorAll("script"));
    assert.equal(scripts.length, 2);
    assert.equal(dom.window.__asyncRan, true);
  } finally {
    teardownDom();
  }
});

test("error event on blocking external script falls through without stalling subsequent scripts", () => {
  const dom = setupDom();
  try {
    dom.window.__afterError = false;
    injectSiteAnalyticsCode(
      '<script src="https://static.cloudflareinsights.com/beacon.min.js"></script><script>window.__afterError = true;</script>',
    );

    const external = dom.window.document.head.querySelector("script");
    assert.ok(external);
    assert.equal(dom.window.__afterError, false);

    external.dispatchEvent(new dom.window.Event("error"));
    assert.equal(dom.window.__afterError, true);
  } finally {
    teardownDom();
  }
});

test("5000ms timeout on stalled external script falls through to subsequent scripts", (t) => {
  t.mock.timers.enable({ apis: ["setTimeout"] });
  const dom = setupDom();
  try {
    dom.window.__afterTimeout = false;
    injectSiteAnalyticsCode(
      '<script src="https://hm.baidu.com/stalled.js"></script><script>window.__afterTimeout = true;</script>',
    );

    assert.equal(dom.window.__afterTimeout, false);
    t.mock.timers.tick(4999);
    assert.equal(dom.window.__afterTimeout, false);
    t.mock.timers.tick(1);
    assert.equal(dom.window.__afterTimeout, true);
  } finally {
    teardownDom();
  }
});

test("rebuilds and executes nested <script> nodes inside containers in document order", () => {
  const dom = setupDom();
  try {
    dom.window.__nested = [];
    injectSiteAnalyticsCode(
      '<div data-analytics-wrap="1"><span>tag</span><script>window.__nested.push("inside-1");</script><div><script>window.__nested.push("inside-2");</script></div></div>',
    );

    assert.deepEqual(dom.window.__nested, ["inside-1", "inside-2"]);
    assert.ok(dom.window.document.head.querySelector('[data-analytics-wrap="1"] span'));
  } finally {
    teardownDom();
  }
});
