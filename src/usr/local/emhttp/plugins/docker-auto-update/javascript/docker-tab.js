/* SPDX-License-Identifier: GPL-2.0-or-later
 *
 * Docker Auto Update: adds an "auto-update" checkbox under the update status of every container on
 * the Docker tab that Unraid manages (the rows that have an autostart switch; Compose and other
 * third-party containers have none and cannot be updated by Unraid). Unraid rebuilds the list on
 * every refresh, so a MutationObserver puts the checkboxes back each time.
 */
(function (global) {
  "use strict";

  const MARK = "data-dau-container";

  /** Call from any page; does nothing unless the Docker tab's container list is on it. */
  function start(options) {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", () => init(options));
    } else {
      init(options);
    }
  }

  function init(options) {
    const list = document.getElementById("docker_list");
    if (!list) return null;
    const enabled = new Set(options.containers || []);
    const refresh = () => decorate(document, enabled, options);
    const observer = new MutationObserver(refresh);
    observer.observe(list, { childList: true });
    refresh();
    return observer;
  }

  /** Adds the checkbox to every container row that has none yet; returns how many were added. */
  function decorate(root, enabled, options) {
    let added = 0;
    for (const autostart of root.querySelectorAll("input.autostart[container]")) {
      const row = autostart.closest("tr");
      const cell = row && row.querySelector("td.updatecolumn");
      if (!cell || cell.querySelector(`[${MARK}]`)) continue;
      const label = toggle(autostart.getAttribute("container"), enabled, options);
      cell.appendChild(options.view === "advanced" ? advancedOnly(label) : label);
      added++;
    }
    return added;
  }

  /**
   * Unraid hides .advanced elements in Basic View and toggles them with the view switch. It shows
   * them right after loading the list, before the observer adds this one, so start in the right state.
   */
  function advancedOnly(label) {
    const wrapper = document.createElement("div");
    wrapper.className = "advanced";
    const advanced = /(?:^|;\s*)docker_listview_mode=advanced(?:;|$)/.test(document.cookie);
    wrapper.style.display = advanced ? "block" : "none";
    wrapper.append(label);
    return wrapper;
  }

  function toggle(name, enabled, options) {
    const label = document.createElement("label");
    label.className = "dau-toggle";
    label.setAttribute(MARK, name);
    label.title = options.title || "";
    const box = document.createElement("input");
    box.type = "checkbox";
    box.checked = enabled.has(name);
    box.addEventListener("change", () => save(name, box, enabled, options));
    label.append(box, ` ${options.label || "auto-update"}`);
    return label;
  }

  function save(name, box, enabled, options) {
    const on = box.checked;
    box.disabled = true;
    global.jQuery
      .post(options.api, { action: "toggle", container: name, enabled: on ? "1" : "0" }, null, "json")
      .done((reply) => {
        enabled.clear();
        for (const other of (reply && reply.containers) || []) enabled.add(other);
        box.checked = enabled.has(name);
      })
      .fail(() => {
        box.checked = !on;
      })
      .always(() => {
        box.disabled = false;
      });
  }

  global.DockerAutoUpdate = { start, init, decorate };
})(window);
