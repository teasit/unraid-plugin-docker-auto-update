/* SPDX-License-Identifier: GPL-2.0-or-later
 *
 * Docker Auto Update: the settings page (Settings › User Utilities › Docker Auto Update). Saves the
 * global settings, the per-container switches, and the per-container dialog: update window and
 * pre-update check script, with a button that runs the script once to try it.
 *
 * Update windows are strings the server understands (include/Window.php): "" for any time,
 * "02:00-05:00" for every day, "Sat,Sun 22:00-02:00" for some days.
 */
(function (global) {
  "use strict";

  const DAYS = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];

  /** "Sat,Sun 22:00-02:00" → { days: [6, 7], start: "22:00", end: "02:00" }; null for "" or "any" */
  function parseWindow(spec) {
    const text = (spec || "").trim();
    if (text === "" || text.toLowerCase() === "any") return null;
    const match = /^(?:(\S+)\s+)?(\d{2}:\d{2})-(\d{2}:\d{2})$/.exec(text);
    if (!match) return null;
    const days = match[1] ? match[1].split(",").map((day) => DAYS.indexOf(day) + 1).filter((day) => day > 0) : [1, 2, 3, 4, 5, 6, 7];
    return { days, start: match[2], end: match[3] };
  }

  /** the reverse of parseWindow; "" when it cannot be a window (no day, or start equals end) */
  function formatWindow(window) {
    if (!window || !window.start || !window.end || window.start === window.end || !window.days.length) return "";
    const days = [...new Set(window.days)].sort((a, b) => a - b);
    const times = `${window.start}-${window.end}`;
    return days.length === 7 ? times : `${days.map((day) => DAYS[day - 1]).join(",")} ${times}`;
  }

  /** read the window fields (start, end, day boxes) inside an element */
  function readWindow(fields) {
    return formatWindow({
      start: fields.querySelector(".dau-start").value,
      end: fields.querySelector(".dau-end").value,
      days: [...fields.querySelectorAll(".dau-days input:checked")].map((box) => Number(box.value)),
    });
  }

  function writeWindow(fields, spec) {
    const window = parseWindow(spec) || { days: [1, 2, 3, 4, 5, 6, 7], start: "03:00", end: "05:00" };
    fields.querySelector(".dau-start").value = window.start;
    fields.querySelector(".dau-end").value = window.end;
    for (const box of fields.querySelectorAll(".dau-days input")) box.checked = window.days.includes(Number(box.value));
  }

  /** the window a form asks for: mode "any" → "", "global" → null (container only), else the fields */
  function chosenWindow(mode, fields) {
    if (mode === "any") return { ok: true, value: "" };
    if (mode === "global") return { ok: true, value: null };
    const value = readWindow(fields);
    return value ? { ok: true, value } : { ok: false, error: "Pick at least one day, and a start that differs from the end." };
  }

  function init(options) {
    const $ = global.jQuery;
    const message = $("#dau-message");

    function post(data, done) {
      message.removeClass("dau-error").text("");
      return $.post(options.api, data, null, "json")
        .done((reply) => {
          message.text(data.action === "check" ? " Checking…" : " Saved.");
          if (done) done(reply);
        })
        .fail((xhr) => {
          const reply = xhr.responseJSON || {};
          message.addClass("dau-error").text(` ${reply.error || "Request failed"}`);
        });
    }

    // --- global settings ---
    const form = document.getElementById("dau-settings");
    const field = (name) => form.querySelector(`[name=${name}]`);
    const globalMode = field("window_mode");
    const globalFields = form.querySelector(".dau-window");
    const showGlobal = () => {
      globalFields.hidden = globalMode.value !== "window";
    };
    writeWindow(globalFields, options.window);
    globalMode.value = options.window ? "window" : "any";
    showGlobal();
    globalMode.addEventListener("change", showGlobal);
    form.querySelector(".dau-apply").addEventListener("click", () => {
      const window = chosenWindow(globalMode.value === "window" ? "custom" : "any", globalFields);
      if (!window.ok) {
        message.addClass("dau-error").text(` ${window.error}`);
        return;
      }
      post({ action: "settings", interval: field("interval").value, notify: field("notify").value, window: window.value, tab_view: field("tab_view").value });
    });
    form.querySelector(".dau-check").addEventListener("click", () => post({ action: "check" }));

    // --- per-container switches ---
    $("#dau-containers input.dau-container").on("change", function () {
      const box = this;
      box.disabled = true;
      post({ action: "toggle", container: $(box).data("container"), enabled: box.checked ? "1" : "0" })
        .fail(() => {
          box.checked = !box.checked;
        })
        .always(() => {
          box.disabled = false;
        });
    });

    // --- per-container dialog ---
    const dialog = document.getElementById("dau-dialog");
    if (!dialog) return;
    const box = dialog.querySelector(".dau-dialog-box");
    const fields = dialog.querySelector(".dau-window");
    const mode = dialog.querySelector("select[name=dialog_window]");
    const where = dialog.querySelector("select[name=dialog_precheck]");
    const script = dialog.querySelector("textarea");
    const output = dialog.querySelector(".dau-test-output");
    const note = dialog.querySelector(".dau-dialog-message");
    let current = null;

    const showFields = () => {
      fields.hidden = mode.value !== "custom";
    };
    mode.addEventListener("change", showFields);
    const say = (text, error) => {
      note.textContent = text;
      note.classList.toggle("dau-error", !!error);
    };
    const close = () => {
      dialog.hidden = true;
      current = null;
    };

    function open(name) {
      const settings = options.containers[name] || { window: "", precheck: "host", script: "" };
      current = name;
      dialog.querySelector(".dau-dialog-name").textContent = name;
      mode.value = settings.window === "" ? "global" : settings.window === "any" ? "any" : "custom";
      writeWindow(fields, settings.window === "any" ? "" : settings.window || options.window);
      where.value = settings.precheck;
      script.value = settings.script;
      output.hidden = true;
      output.textContent = "";
      say("");
      showFields();
      // the dialog takes the page's own colours, whatever the theme
      const background = [document.body, document.documentElement]
        .map((el) => global.getComputedStyle(el).backgroundColor)
        .find((colour) => colour && colour !== "transparent" && !/rgba\(.*,\s*0\)$/.test(colour));
      box.style.backgroundColor = background || "#fff";
      dialog.hidden = false;
      script.focus();
    }

    function containerData() {
      const window = chosenWindow(mode.value, fields);
      if (!window.ok) {
        say(window.error, true);
        return null;
      }
      return {
        container: current,
        window: window.value === null ? "" : window.value || "any",
        precheck: where.value,
        script: script.value,
      };
    }

    $("#dau-containers .dau-edit").on("click", function () {
      open($(this).data("container"));
    });
    dialog.querySelector(".dau-cancel").addEventListener("click", close);
    dialog.addEventListener("keydown", (event) => {
      if (event.key === "Escape") close();
    });
    dialog.querySelector(".dau-save").addEventListener("click", () => {
      const data = containerData();
      if (!data) return;
      say("Saving…");
      $.post(options.api, { action: "container", ...data }, null, "json")
        .done(() => global.location.reload())
        .fail((xhr) => say((xhr.responseJSON || {}).error || "Saving failed", true));
    });
    dialog.querySelector(".dau-test").addEventListener("click", () => {
      const data = containerData();
      if (!data) return;
      say(`Running the check (at most ${options.timeout} seconds)…`);
      output.hidden = true;
      $.post(options.api, { action: "test", container: data.container, precheck: data.precheck, script: data.script }, null, "json")
        .done((reply) => {
          say(`Result: ${reply.verdict}, after ${reply.seconds} s`, reply.code !== 0);
          output.textContent = reply.output || "(no output)";
          output.hidden = false;
        })
        .fail((xhr) => say((xhr.responseJSON || {}).error || "The test failed", true));
    });
  }

  global.DockerAutoUpdateSettings = { init, parseWindow, formatWindow, readWindow, writeWindow, chosenWindow };
})(window);
