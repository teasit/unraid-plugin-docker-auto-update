# Docker Auto Update for Unraid

<img src="icon.png" alt="" width="96" align="right">

An Unraid plugin that adds an **auto-update** checkbox to every container on the Docker tab. Ticked
containers are checked against their registry every minute (or at the interval you choose) and
recreated with Unraid's own update script as soon as a new image is published, exactly as if you
had clicked "apply update".

- Works with containers created from Unraid templates. Docker Compose and other third-party
  containers get no checkbox, because Unraid cannot recreate them.
- Uses Unraid's own code for everything: the registry lookup (including private registries and
  GHCR), the update itself, and the "up-to-date" status on the Docker tab, which stays accurate.
- Optional notifications for updates and failures.
- Settings under **Settings → User Utilities → Docker Auto Update**: check interval,
  notifications, and the same per-container switches as the Docker tab.

Requires Unraid 7.0 or newer.

> [!NOTE]
> An update restarts the container. Only tick containers where a restart at any time is fine.

## Install

In Unraid, open **Plugins → Install Plugin** and paste:

```
https://github.com/teasit/unraid-plugin-docker-auto-update/releases/latest/download/docker-auto-update.plg
```

Unraid downloads this file and the package without logging in, so this only works once the
repository is public and has a release.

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

## Releasing

Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/) (`feat:`,
`fix:`, …). On every push to `main`, release-please updates an open release PR with the next
version and changelog. **Merging that PR publishes the release:** it tags `vX.Y.Z`, creates the
GitHub release, and CI builds that tag and attaches `docker-auto-update.plg` and the `.txz` to it.
Unraid's update check then finds the new version through `releases/latest/download`.

release-please uses `GITHUB_TOKEN` unless a GitHub App is configured. In that case, set the
`RELEASE_APP_CLIENT_ID` variable and the `RELEASE_APP_PRIVATE_KEY` secret. This matters because
pull requests opened with `GITHUB_TOKEN` don't start their own checks; push a commit to the
release PR, or close and reopen it, to run them.

## Publishing in Community Apps

1. Make the repository public. Community Apps requires that, and so does installing from a
   release.
2. Publish at least one release.
3. Optionally, open a support thread on the Unraid forums. Put its URL in
   `templates/docker-auto-update.xml` (`<Support>`), `ca_profile.xml` (`<Forum>`) and the
   `support` attribute in `plugin/docker-auto-update.plg`.
4. Submit the repository at <https://ca.unraid.net/submit/new>. Run Validate and Scan, then send
   it for review. Plugin submissions are always reviewed by hand.

## License

[GPL-2.0-or-later](LICENSE)
