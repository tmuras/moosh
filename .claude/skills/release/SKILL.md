---
name: release
description: Cut the next moosh2 release — bump version, add debian/changelog entry, commit and push to 2.x, build the signed Debian source package and upload it to the Launchpad PPA. Use when cutting a new moosh2 release.
---

# Release moosh2

Run from the repository root, on the `2.x` branch. Do the steps in order and stop on the first failure.

## 0. Pre-flight

- `git branch --show-current` must be `2.x`; `git status --short` must show no modified tracked files (untracked files are fine). If not, stop and tell the user.
- `git pull --ff-only` so the release is built on top of `origin/2.x`.

## 1. Prepare the release

- Read the current version from @src/Application.php (`public const VERSION`).
- Increase the minor version by 1 (for example 2.9 -> 2.10) and update it in @src/Application.php.
- Regenerate the shell completions: `php bin/generate-completions.php`.
- Add an entry at the TOP of @debian/changelog in this format (X = new version, date from `date -R`):

```
moosh2 (2.X-1) noble; urgency=medium

  * Upstream release 2.X

 -- Tomasz Muras <nexor1984@gmail.com>  Tue, 09 Jun 2026 13:16:50 +0200
```

(a blank line between the new entry and the previous one.)

## 2. Commit and push to 2.x

- Commit only `src/Application.php`, `debian/changelog` and `completions/` with message `Release 2.X`.
- Pushing publishes the release commit and triggers the CI workflows (tests and the `phar-latest` build). Ask the user for confirmation, then `git push origin 2.x`.

## 3. Build the Debian source package

- `composer install --no-dev --classmap-authoritative` (the orig tarball must contain a production `vendor/`; Launchpad builds offline).
- `bin/build-deb-source.sh` — creates `../moosh2_2.X.orig.tar.gz` and a signed source package with `debuild -S -sa`. Signing needs the user's GPG key and may ask for a passphrase; if it cannot run non-interactively, ask the user to run it themselves (`! bin/build-deb-source.sh`).
- Check that `../moosh2_2.X-1_source.changes` exists.
- Afterwards restore the dev dependencies with `composer install`.

## 4. Upload to the Launchpad PPA

- Uploading is outward-facing and cannot be undone (a version can only be uploaded once). Ask the user for confirmation first.
- `dput ppa:zabuch/ppa ../moosh2_2.X-1_source.changes`
- Report the version uploaded. Launchpad then builds it and emails the result; the package installs `/usr/bin/moosh2`.

If Launchpad rejects an upload, fix the cause and release again with a new minor version (or a `-2` revision in the changelog). Never reuse a version that was already uploaded.
