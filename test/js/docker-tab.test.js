// SPDX-License-Identifier: GPL-2.0-or-later
//
// The Docker tab script against the row markup Unraid renders (test/fixtures/docker-list.html),
// with jQuery as on Unraid pages and $.post stubbed.

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { JSDOM } from "jsdom";

const require = createRequire(import.meta.url);
const read = (path) => readFileSync(new URL(path, import.meta.url), "utf8");
const jquery = readFileSync(require.resolve("jquery/dist/jquery.js"), "utf8");
const script = read("../../src/usr/local/emhttp/plugins/docker-auto-update/javascript/docker-tab.js");
const rows = read("../fixtures/docker-list.html");

const OPTIONS = { containers: ["partyslop"], api: "/plugins/docker-auto-update/include/Api.php", label: "auto-update" };

function page(body = `<table id="docker_containers"><tbody id="docker_list">${rows}</tbody></table>`) {
  const dom = new JSDOM(`<!doctype html><html><body>${body}</body></html>`, { runScripts: "outside-only", url: "http://tower/Docker" });
  const { window } = dom;
  window.eval(jquery);
  window.eval(script);
  const posts = [];
  // record each POST and let the test settle it
  window.jQuery.post = (url, data) => {
    const deferred = window.jQuery.Deferred();
    posts.push({ url, data: { ...data }, deferred }); // copy: objects from the page's realm never deepEqual

    return deferred.promise();
  };
  return { window, document: window.document, posts };
}

const toggles = (document) =>
  Object.fromEntries(
    [...document.querySelectorAll("[data-dau-container]")].map((label) => [
      label.getAttribute("data-dau-container"),
      label.querySelector("input").checked,
    ]),
  );
const box = (document, name) => document.querySelector(`[data-dau-container="${name}"] input`);
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

test("adds a checkbox to containers created from Unraid templates only", () => {
  const { window, document } = page();
  window.DockerAutoUpdate.init(OPTIONS);
  assert.deepEqual(toggles(document), { partyslop: true, "my.app-1": false });
  const label = document.querySelector('[data-dau-container="partyslop"]');
  assert.ok(label.closest("td").classList.contains("updatecolumn"));
  assert.equal(label.textContent.trim(), "auto-update");
});

test("adding is idempotent", () => {
  const { window, document } = page();
  window.DockerAutoUpdate.init(OPTIONS);
  assert.equal(window.DockerAutoUpdate.decorate(document, new Set(), OPTIONS), 0);
  assert.equal(document.querySelectorAll("[data-dau-container]").length, 2);
});

test("puts the checkboxes back when Unraid reloads the list", async () => {
  const { window, document } = page();
  window.DockerAutoUpdate.init(OPTIONS);
  document.getElementById("docker_list").innerHTML = rows; // what loadlist() does
  await tick();
  assert.deepEqual(toggles(document), { partyslop: true, "my.app-1": false });
});

test("advanced view only: follows Unraid's view switch, also after a reload of the list", async () => {
  const { window, document } = page();
  const $ = window.jQuery;
  const shown = () => [...document.querySelectorAll("[data-dau-container]")].map((label) => window.getComputedStyle(label.parentElement).display);
  window.DockerAutoUpdate.init({ ...OPTIONS, view: "advanced" });
  assert.deepEqual(toggles(document), { partyslop: true, "my.app-1": false });
  assert.deepEqual(shown(), ["none", "none"]);

  // what the switch on the Docker tab does, without the animation
  $(".advanced").toggle();
  document.cookie = "docker_listview_mode=advanced";
  assert.deepEqual(shown(), ["block", "block"]);

  document.getElementById("docker_list").innerHTML = rows;
  $(".advanced").show(); // loadlist() does this before the observer runs
  await tick();
  assert.deepEqual(shown(), ["block", "block"]);

  $(".advanced").toggle();
  assert.deepEqual(shown(), ["none", "none"]);
});

test("all views: Unraid's view switch leaves the checkbox alone", () => {
  const { window, document } = page();
  window.DockerAutoUpdate.init({ ...OPTIONS, view: "all" });
  assert.equal(document.querySelectorAll("[data-dau-container]").length, 2);
  assert.equal(document.querySelector(".advanced [data-dau-container]"), null);
});

test("ticking a box saves it and keeps the server's list", async () => {
  const { window, document, posts } = page();
  window.DockerAutoUpdate.init(OPTIONS);
  const app = box(document, "my.app-1");
  app.checked = true;
  app.dispatchEvent(new window.Event("change"));
  assert.equal(posts.length, 1);
  assert.equal(posts[0].url, OPTIONS.api);
  assert.deepEqual(posts[0].data, { action: "toggle", container: "my.app-1", enabled: "1" });
  assert.equal(app.disabled, true);
  posts[0].deferred.resolve({ containers: ["partyslop", "my.app-1"] });
  assert.equal(app.disabled, false);
  assert.equal(app.checked, true);

  // the new state survives a reload of the list
  document.getElementById("docker_list").innerHTML = rows;
  await tick();
  assert.deepEqual(toggles(document), { partyslop: true, "my.app-1": true });
});

test("a failed save puts the box back", () => {
  const { window, document, posts } = page();
  window.DockerAutoUpdate.init(OPTIONS);
  const slop = box(document, "partyslop");
  slop.checked = false;
  slop.dispatchEvent(new window.Event("change"));
  assert.deepEqual(posts[0].data, { action: "toggle", container: "partyslop", enabled: "0" });
  posts[0].deferred.reject();
  assert.equal(slop.checked, true);
  assert.equal(slop.disabled, false);
});

test("does nothing on pages without the container list", () => {
  const { window, document } = page("<div>Dashboard</div>");
  assert.equal(window.DockerAutoUpdate.init(OPTIONS), null);
  window.DockerAutoUpdate.start(OPTIONS);
  assert.equal(document.querySelectorAll("[data-dau-container]").length, 0);
});
