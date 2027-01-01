// SPDX-License-Identifier: GPL-2.0-or-later
//
// The settings page script: window helpers, and the per-container dialog against a copy of the
// page's markup, with jQuery as on Unraid pages and $.post stubbed.

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { JSDOM } from "jsdom";

const require = createRequire(import.meta.url);
const jquery = readFileSync(require.resolve("jquery/dist/jquery.js"), "utf8");
const script = readFileSync(
  new URL("../../src/usr/local/emhttp/plugins/docker-auto-update/javascript/settings.js", import.meta.url),
  "utf8",
);

const days = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"]
  .map((day, i) => `<label><input type="checkbox" value="${i + 1}">${day}</label>`)
  .join("");
const fields = `<span class="dau-window"><input type="time" class="dau-start"> to <input type="time" class="dau-end"> <span class="dau-days">${days}</span></span>`;
// the parts of DockerAutoUpdate.page the script works with
const PAGE = `
<form id="dau-settings">
  <select name="interval"><option value="1">1</option><option value="15">15</option></select>
  <select name="window_mode"><option value="any">any</option><option value="window">window</option></select>${fields}
  <select name="notify"><option value="all">all</option></select>
  <select name="tab_view"><option value="all">all</option><option value="advanced">advanced</option></select>
  <input type="button" class="dau-apply"><input type="button" class="dau-check"><span id="dau-message"></span>
</form>
<table id="dau-containers"><tbody><tr>
  <td><input type="checkbox" class="dau-container" data-container="plex"></td>
  <td><input type="button" class="dau-edit" data-container="plex"></td>
</tr></tbody></table>
<div id="dau-dialog" hidden><div class="dau-dialog-box">
  <span class="dau-dialog-name"></span>
  <select name="dialog_window"><option value="global">g</option><option value="any">a</option><option value="custom">c</option></select>${fields}
  <textarea></textarea>
  <select name="dialog_precheck"><option value="host">h</option><option value="container">c</option></select>
  <pre class="dau-test-output" hidden></pre>
  <input type="button" class="dau-save"><input type="button" class="dau-test"><input type="button" class="dau-cancel"><span class="dau-dialog-message"></span>
</div></div>`;

const OPTIONS = {
  api: "/plugins/docker-auto-update/include/Api.php",
  window: "Sat,Sun 02:00-05:00",
  containers: { plex: { window: "", precheck: "container", script: "exit 0\n" } },
  timeout: 60,
};

function page() {
  const dom = new JSDOM(`<!doctype html><html><body>${PAGE}</body></html>`, { runScripts: "outside-only" });
  const { window } = dom;
  window.eval(jquery);
  window.eval(script);
  const posts = [];
  window.jQuery.post = (url, data) => {
    const deferred = window.jQuery.Deferred();
    posts.push({ url, data: { ...data }, deferred });
    return deferred.promise();
  };
  return { window, document: window.document, posts, S: window.DockerAutoUpdateSettings };
}

const plain = (value) => JSON.parse(JSON.stringify(value)); // objects from the page's realm never deepEqual
const click = (window, el) => el.dispatchEvent(new window.Event("click"));
const change = (window, el) => el.dispatchEvent(new window.Event("change"));

test("windows: parse and format", () => {
  const { window, S } = page();
  assert.equal(S.parseWindow(""), null);
  assert.equal(S.parseWindow("any"), null);
  assert.deepEqual(plain(S.parseWindow("02:00-05:00")), { days: [1, 2, 3, 4, 5, 6, 7], start: "02:00", end: "05:00" });
  assert.deepEqual(plain(S.parseWindow("Sat,Sun 22:00-02:00").days), [6, 7]);
  assert.equal(S.formatWindow(new window.Object({ days: [7, 6], start: "22:00", end: "02:00" })), "Sat,Sun 22:00-02:00");
  assert.equal(S.formatWindow({ days: [1, 2, 3, 4, 5, 6, 7], start: "02:00", end: "05:00" }), "02:00-05:00");
  assert.equal(S.formatWindow({ days: [], start: "02:00", end: "05:00" }), "");
  assert.equal(S.formatWindow({ days: [1], start: "02:00", end: "02:00" }), "");
});

test("global settings: shows the saved window and saves a new one", () => {
  const { window, document, posts, S } = page();
  S.init(OPTIONS);
  const form = document.getElementById("dau-settings");
  const mode = form.querySelector("[name=window_mode]");
  const globalFields = form.querySelector(".dau-window");
  assert.equal(mode.value, "window");
  assert.equal(globalFields.hidden, false);
  assert.equal(S.readWindow(globalFields), "Sat,Sun 02:00-05:00");

  globalFields.querySelector('input[value="1"]').checked = true;
  form.querySelector("[name=tab_view]").value = "advanced";
  click(window, form.querySelector(".dau-apply"));
  assert.deepEqual(posts[0].data, { action: "settings", interval: "1", notify: "all", window: "Mon,Sat,Sun 02:00-05:00", tab_view: "advanced" });

  mode.value = "any";
  change(window, mode);
  assert.equal(globalFields.hidden, true);
  click(window, form.querySelector(".dau-apply"));
  assert.equal(posts[1].data.window, "");
});

test("global settings: no day ticked is refused before saving", () => {
  const { window, document, posts, S } = page();
  S.init(OPTIONS);
  const form = document.getElementById("dau-settings");
  for (const box of form.querySelectorAll(".dau-days input")) box.checked = false;
  click(window, form.querySelector(".dau-apply"));
  assert.equal(posts.length, 0);
  assert.match(document.getElementById("dau-message").textContent, /at least one day/);
});

test("dialog: opens with the container's settings and saves a multi-line script", () => {
  const { window, document, posts, S } = page();
  S.init(OPTIONS);
  const dialog = document.getElementById("dau-dialog");
  click(window, document.querySelector(".dau-edit"));
  assert.equal(dialog.hidden, false);
  assert.equal(dialog.querySelector(".dau-dialog-name").textContent, "plex");
  assert.equal(dialog.querySelector("select[name=dialog_window]").value, "global");
  assert.equal(dialog.querySelector(".dau-window").hidden, true);
  assert.equal(dialog.querySelector("select[name=dialog_precheck]").value, "container");
  assert.equal(dialog.querySelector("textarea").value, "exit 0\n");

  const mode = dialog.querySelector("select[name=dialog_window]");
  mode.value = "custom";
  change(window, mode);
  assert.equal(dialog.querySelector(".dau-window").hidden, false);
  dialog.querySelector(".dau-start").value = "23:00";
  dialog.querySelector(".dau-end").value = "01:00";
  dialog.querySelector("textarea").value = "if busy; then\n  exit 1\nfi";
  click(window, dialog.querySelector(".dau-save"));
  assert.deepEqual(posts[0].data, {
    action: "container",
    container: "plex",
    window: "Sat,Sun 23:00-01:00",
    precheck: "container",
    script: "if busy; then\n  exit 1\nfi",
  });
});

test("dialog: 'any time' and 'global' are sent as the server expects", () => {
  const { window, document, posts, S } = page();
  S.init(OPTIONS);
  const dialog = document.getElementById("dau-dialog");
  const mode = dialog.querySelector("select[name=dialog_window]");
  click(window, document.querySelector(".dau-edit"));
  mode.value = "any";
  click(window, dialog.querySelector(".dau-save"));
  mode.value = "global";
  click(window, dialog.querySelector(".dau-save"));
  assert.deepEqual(
    posts.map((post) => post.data.window),
    ["any", ""],
  );
});

test("dialog: test runs the unsaved script and shows its output", () => {
  const { window, document, posts, S } = page();
  S.init(OPTIONS);
  const dialog = document.getElementById("dau-dialog");
  click(window, document.querySelector(".dau-edit"));
  dialog.querySelector("textarea").value = "echo hi\nexit 1";
  click(window, dialog.querySelector(".dau-test"));
  assert.deepEqual(posts[0].data, { action: "test", container: "plex", precheck: "container", script: "echo hi\nexit 1" });
  posts[0].deferred.resolve({ code: 1, output: "hi", verdict: "not now (exit 1)", seconds: 0.1 });
  const output = dialog.querySelector(".dau-test-output");
  assert.equal(output.hidden, false);
  assert.equal(output.textContent, "hi");
  assert.match(dialog.querySelector(".dau-dialog-message").textContent, /not now \(exit 1\)/);
});

test("dialog: cancel closes it", () => {
  const { window, document, S } = page();
  S.init(OPTIONS);
  click(window, document.querySelector(".dau-edit"));
  click(window, document.querySelector(".dau-cancel"));
  assert.equal(document.getElementById("dau-dialog").hidden, true);
});
