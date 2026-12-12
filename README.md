# Docker Auto Update for Unraid

An Unraid plugin that adds an **auto-update** checkbox to every container on the Docker tab.
Auto-update interval is configurable. The update is applied using Unraid's own update script, which runs when you press "apply update".

> [!IMPORTANT]
> Requires Unraid 7.0 or newer.
  
> [!WARNING]
> An update restarts the container. Only tick containers where a restart at any time is fine.

<img width="436" height="182" alt="image" src="https://github.com/user-attachments/assets/f1452b8c-ecbf-461a-b087-c23332c8bc72" />


## Install

In Unraid, open **Plugins → Install Plugin** and paste:

```
https://github.com/teasit/unraid-plugin-docker-auto-update/releases/latest/download/docker-auto-update.plg
```

Settings can be found under **Settings → User Utilities → Docker Auto Update**.
<img width="932" height="461" alt="image" src="https://github.com/user-attachments/assets/e6f56db0-6d81-45d9-930c-9f3a9b680821" />


### Development builds

Every push to `main` and every pull request builds the plugin. Get the build from the
**Artifacts** section of the workflow run (kept for 14 days). No release holds a development
package, so copy it to the flash drive before installing:

```sh
mkdir -p /boot/config/plugins/docker-auto-update
cp docker-auto-update-*-noarch-1.txz /boot/config/plugins/docker-auto-update/
plugin install /path/to/docker-auto-update.plg
```

Unraid finds the package there, checks its SHA256 against the `.plg`, and skips the download.

## How it works

- A background loop (`scripts/daemon`) runs `scripts/check.php` every interval, or within about
  5 seconds of saving the settings, pressing "Check now" or ticking a box. The plugin's install
  step starts the loop, and Unraid reinstalls plugins at every boot.
- For each ticked container, the check compares the registry digest of the container's image
  tag with the local image. It also notices when a newer image is already pulled but the container
  still runs the old one. If either is out of date, it runs Unraid's
  `dynamix.docker.manager/scripts/update_container`.
- It never loops. If the registry and the local image still disagree after an update, the plugin
  waits for the next new image. After a failed update, it retries after an hour, or as soon as a
  newer image appears.
- Containers pinned to a digest (`image@sha256:…`) are skipped. The check also stays out of the
  way while you update containers from the Docker tab.
- Messages go to the syslog with the tag `docker-auto-update`. Each lasting problem, such as a
  registry that can't be reached, is logged once.
- Files: settings in `/boot/config/plugins/docker-auto-update/docker-auto-update.cfg`, the last
  results in `/var/local/docker-auto-update/state.json` (RAM).

Removing the plugin stops the loop and deletes its files, including the settings.

### Why the plugin version is a date

Unraid compares plugin versions as plain text (`strcmp`), which breaks semantic versions
(`"0.10.0" < "0.9.0"`). The `.plg` therefore uses the UTC commit time, `YYYY.MM.DD.HHMM`, which
sorts correctly as text. Git tags, GitHub releases and the changelog use semantic versions.

## Development

```
src/                     the package: copied to / on the server
  usr/local/emhttp/plugins/docker-auto-update/
    DockerAutoUpdate.page      settings page
    DockerAutoUpdateTab.page   loads javascript/docker-tab.js on every page (Menu="Buttons")
    include/                   Config, Decision (pure logic), State, Api.php (POST endpoint)
    scripts/                   check.php, daemon, rc.docker-auto-update
plugin/docker-auto-update.plg  .plg template, filled in by scripts/build.sh
scripts/build.sh         builds dist/*.txz and dist/docker-auto-update.plg
test/                    tests (see below)
templates/, ca_profile.xml     Community Apps listing
```

```sh
npm ci
npm run lint        # shellcheck, node --check
npm test            # Docker tab script with jsdom, against Unraid's row markup
npm run test:php    # in php:8.3-cli: PHP lint, unit tests, integration tests against a fake Unraid
npm run test:build  # builds twice and checks the .plg as Unraid reads it
npm run build       # dist/
```

The integration test runs the real `check.php`, `Api.php` and background loop. Fake Unraid files
(`test/php/fake`) sit at the real Unraid paths, so it only runs inside a container.


## License

[GPL-2.0-or-later](LICENSE)
