# Unified Plesk extension (working name: sslplugin)

One Plesk extension for TheSSLStore and GoGetSSL certificate tokens, talking only to the GGS Gateway.
Plan and tracker: see the "Unified Plesk extension" plan document and tracker sheet.

## Layout

- `meta.xml`, `htdocs/`, `plib/` - the Plesk extension (controllers, views, scripts, `plib/library` = the Plesk adapter).
- `plib/vendor/core/` - the **shared core**, the same code the cPanel plugin runs. It is NOT in this repository:
  `tools/build.sh` copies it from the cPanel plugin's repository at the commit named in `core.lock`
  (without the cPanel-only folders). Move `core.lock` on purpose, after both plugins' tests pass.
- `plib/library/Guard.php` - the wall between customers. Extension code runs as Plesk's own user for
  everybody, so every domain must come from the guard.

## Working on it

    bash tools/qa.sh          # build, lint with the panel PHP, install on the dev server, run the self-check
    bash tools/qa.sh lint

`tools/qa.env` (not in git) names the dev server: `QA_HOST`, `QA_KEY`.

The extension ID and name are placeholders until the product name is decided.
