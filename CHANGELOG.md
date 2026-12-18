# Changelog

All notable changes to this project will be documented in this file, in reverse chronological order by release.

## Unreleased

First version.

### Added

- `wp-clean-export pull`, `export`, `import` and `check`: a copy of a WordPress database without personal data. The exporter runs on the server through WP-CLI, reads the database in one read-only snapshot and writes nothing there.
- Built-in rules for WordPress and common plugins. What no rule names is not exported and appears in the report.
- `config/clean-export.php`: the rules of a site, as lists. A mistake in this file stops the run.
- `keep_accounts`: the domains and addresses whose accounts stay. There is no default.
- `postmeta_parts`: the public parts of a record that mixes public and private data, with conditions per record.
- Email addresses are removed from the photo fields of pictures (`image_meta`).
- The search for addresses also finds encoded ones. It is wider than the cleaner: what cannot be replaced is emptied.
- `pull` and `import` refuse a site that is not clearly a local one, their own source, and a database without WordPress. A stopped import leaves an empty database, or after a hard kill a marker that `check` refuses.
- A file of a post that is not exported stays only when the site shows it: in public content, a term, the active theme, a widget or an option page. The report lists the other ones by ID, and names the settings in which a value was emptied.
- `--redact`: an optional search for names in the texts of settings and forms.
- `public_authors`: on a site that shows its authors, the authors of its published posts keep the name and slug that the site shows, and the user meta keys that the site names. With PublishPress Authors, the author terms of a post decide, and an author term that the site does not show is made up. Off by default.
- A picture in the term meta `avatar` of an author term that stays counts as a file that the site shows.
- Login secrets in user meta, such as two-factor keys and API keys, are never exported, also when a rule in `usermeta` names them.
