---
name: release
description: Cut the next moosh2 release — bump version, add debian/changelog entry, commit and push to 2.x, build the signed Debian source package and upload it to the Launchpad PPA. Use when cutting a new moosh2 release.
---

# Release moosh2

The procedure is the script `~/git/varia/moosh2-release.sh`. It pushes, uploads and publishes without asking for confirmation, and asks only for passphrases (signing key, GPG), so the user runs it in their own terminal: do not run it for them.

    ~/git/varia/moosh2-release.sh                       # full release
    STEPS="moodle deploy" ~/git/varia/moosh2-release.sh # only publish the hashes of new weekly Moodle releases

Before the user runs it, check that the branch is `2.x` and that the work to be released is committed. If the script fails, help to fix the cause; it is safe to run again.

If Launchpad rejects an upload, fix the cause and release again with a new minor version (or a `-2` revision in the changelog). Never reuse a version that was already uploaded.
