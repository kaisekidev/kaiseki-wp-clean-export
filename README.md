# kaiseki/wp-clean-export

Makes a local copy of a WordPress database without personal data.

The clean-up happens on the server, while the data is read. Personal data never leaves the server, and the tool writes nothing there: it sends one PHP file through SSH into WP-CLI, and a clean SQL dump comes back. The package itself is not installed on the server.

## Installation

```bash
composer require --dev kaiseki/wp-clean-export
```

You need PHP 8.2 or newer with `mysqli` on your machine, PHP 8.1 or newer and WP-CLI on the server, and a local MySQL or MariaDB database.

## Use

Run the command in the folder of the project. **`pull` and `import` empty the local database: every table in it goes, also one that does not belong to WordPress.**

```bash
WP_ENV=local DB_HOST=127.0.0.1 DB_NAME=mysite DB_USER=me DB_PASSWORD=secret \
  vendor/bin/wp-clean-export pull --ssh=user@server.example --path=/path/to/site
```

| Command | What it does |
|---|---|
| `pull` | export, check the dump, empty the local database, import, search it for addresses |
| `export --out=FILE` | only write the clean dump, to a new or a normal file, not to a link or a device |
| `import FILE` | empty the local database and import a clean dump; a dump of another tool is refused |
| `check` | search a local database for addresses (set `DB_PREFIX` when it is not `wp_`) |

| Option | What it is |
|---|---|
| `--ssh=USER@HOST` | the SSH login |
| `--path=DIR` | the folder on the server where `wp` works |
| `--port=N` | the SSH port |
| `--wp="php8.3 /usr/local/bin/wp"` | the WP-CLI command on the server, when it is not `wp` |
| `--command="…"` | instead of the four options above: any command that runs `wp eval-file - --skip-wordpress` for the site. Put `exec` in front when you can: then Ctrl-C ends the command itself and not only the shell around it |
| `--site=FILE` | the rules of the site; without it, the tool reads `config/clean-export.php` in the current folder |
| `--db-host`, `--db-name`, `--db-user` | the local database, when it is not in `DB_HOST`, `DB_NAME` and `DB_USER`; the password comes only from `DB_PASSWORD` |
| `--allow-remote-db` | allows a database host that does not look local |
| `--report=FILE` | also writes the messages of the exporter to a file that only you can read |
| `--redact=DIR` | also looks for names, see [below](#look-for-names-optional) |

The command stops at the first problem. A dump that is cut off, damaged or not made by this tool never touches the database. When the import or the check after it fails, or when you stop it, the database is empty afterwards, never half clean. Only a hard stop, such as `kill -9`, a crash, or Ctrl-C in a PHP without the extension `pcntl`, can leave a part of a copy behind. Then the table `wpce_import_not_finished` is still there: `check` refuses this database, and the next import empties it.

Commands that use the local database run only in the right place:

- `WP_ENV` or `WP_ENVIRONMENT_TYPE` must be set, and each of them that is set must be `local`, `development` or `dev`. WordPress takes a site without this setting for production, and so does this tool. `test` is refused, because a public test server can have this name: set `WP_ENV=local` for the one command when your machine uses it.
- The database must be on this machine: `localhost`, `127.0.0.1`, `::1`, a socket, or the database container of DDEV.
- It must not be the database that the dump was made of.
- `pull` and `import` empty only a database that holds a WordPress site, a stopped import or nothing.

### In a script of the project

The connection is not a part of the site file, because the scripts of a project usually have these values already, also for other tasks such as the copy of the uploads. So there is one place for them:

```bash
source .env
source scripts/variables.sh
export WP_ENV DB_HOST DB_NAME DB_USER DB_PASSWORD

vendor/bin/wp-clean-export pull --ssh="$SSH_LOGIN" --port="$SSH_PORT" --path="$PRODUCTION_PATH" --wp="$WP_CLI_CMD" || exit 1
```

`export` is necessary: `source` alone does not pass the variables on to the command.

## What you get

- **Users.** Every account keeps its ID and roles and gets an invented name, login and address and a password that cannot work. Only an account that the site file names in `keep_accounts` stays as it is and can log in. Sessions, application passwords and reset keys go for everybody. On a site that shows its authors, an author keeps the name that the site shows, see [Authors](#authors).
- **Content.** Published posts stay unchanged. Drafts, private posts, posts with a password, revisions and form entries are left out, with their meta. A file that was uploaded to such a post, or to a post that is deleted, is left out too, except when the site shows it. These places count: a post with the rule `content` (its image, a field for files, the content), a term that stays, the active theme, a widget that has a place, the site icon and logo, and the option pages of ACF. There must be a real reference: the ID in a field for a file, or the address of the file on this site. A single number counts only when the name of its field ends like that of a file, such as `hero_image` or `logo_id`, because `_download_expiry` is a number too. The report lists the IDs of the files that are left out.
- **Pictures.** The photo fields that WordPress reads out of a picture (credit, copyright, caption, title, keywords …) stay, but addresses in them become `redacted@example.invalid`.
- **Comments.** The comments of exported posts keep their place and status. Text, name, address and web page are replaced, except for comments by an account that stays. When such a comment holds the address of somebody else, its text is replaced too. IP address and browser are emptied for all.
- **Settings.** Addresses become `redacted@example.invalid`, also in the keys of a list. An address in a form that cannot be replaced, for example with some letters as HTML entities, empties the text that holds it. Passwords, keys and tokens are emptied. They are found by the words in their name, and too much is better than too little: `design_token` is emptied too. The report names each setting in which a value was emptied. A file name with a version, such as `jquery@3.6.0.min.js`, stays, but other names with an `@`, such as `sprite@mobile.svg`, look like an address and are replaced. Serialized values and JSON stay valid.
- **Table definitions.** Comments in them are removed, and so are default texts that hold an address or belong to a column that is exported empty.
- **Logs, carts, orders, statistics, queues, search logs, indexes.** The tables are there and empty.
- **Mail.** Plugins that send mail through a service or copy data to one are switched off, and their settings are left out.

## The site file

The built-in rules for WordPress and common plugins are in [resources/rules.php](resources/rules.php). What a site needs on top is in its own file `config/clean-export.php`. It returns an array of lists, with no code for the tool to run. This is a complete example for an invented site, a guide to museums:

```php
<?php

return [
    // These accounts stay as they are and can log in: a domain, or one whole address.
    'keep_accounts' => ['agency.example', 'editor@museum-guide.example'],

    // Tables without the prefix: 'structure' for an empty table, or the columns to export.
    'tables' => [
        'guide_searches' => 'structure',
        'guide_prices' => 'id post:museum_id title amount note~ !internal_note',
    ],

    // content: unchanged. settings: without addresses and secrets. skip: left out.
    'post_types' => [
        'museum' => 'content',
        'guide_form' => 'settings',
        'booking' => 'skip',
    ],

    // Meta keys per post type. '*' is for all post types.
    'postmeta' => [
        '*' => ['subtitle', 'header_*'],
        'museum' => ['opening_*', 'gallery', '!curator_phone'],
        'guide_form' => ['fields', 'recipient'],
    ],

    // One record that mixes public and private data: only these parts stay.
    'postmeta_parts' => [
        'museum/source_record' => [
            'title',
            'contact.phone if contact.show_phone=1',
            'hours.#.text if hours.#.kind=regular|holiday',
            'rooms.#.note if rooms.#.id in open_rooms.#',
        ],
    ],

    // keep: unchanged. fake: the term stands for a person and gets an invented name. skip: left out.
    'taxonomies' => [
        'region' => 'keep',
        'curator' => 'fake',
    ],
    'termmeta' => [
        'region' => ['map_colour'],
    ],

    'usermeta' => ['favourite_region'],

    // The page of a museum shows its author, with a link to the page of the author.
    'public_authors' => ['post_types' => ['museum'], 'usermeta' => ['description']],

    'options' => ['museumtheme_*', '!museumtheme_newsletter_*'],
];
```

Without a site file only the built-in rules count. That is safe: it exports less, and no account stays.

### The parts

| Part | Form | Meaning |
|---|---|---|
| `keep_accounts` | list | The accounts that stay. `agency.example` means every address at exactly this domain, not at a subdomain. `editor@museum-guide.example` means exactly this account. There is no default. An address with a second `@`, a space or anything behind the domain never matches. Do not name the domain of a public mail service |
| `tables` | `name => rule` | See [Tables](#tables) |
| `post_types` | `name => content, settings or skip` | What happens to posts of this type |
| `post_statuses` | list | More statuses to export. Built in is only `publish`: what you add here is usually not public |
| `postmeta` | `post type => list` | The meta keys to export. The post type must have a rule in `post_types` that exports it |
| `postmeta_parts` | `post type/key => list` | See [Parts of a record](#parts-of-a-record) |
| `taxonomies` | `name => keep, fake or skip` | What happens to terms of this taxonomy |
| `termmeta` | `taxonomy => list` | The meta keys to export. `*` is for all taxonomies, but not for those with `fake`: they export only the keys in their own list |
| `usermeta` | list | The meta keys to export for accounts that are made up, after cleaning. An account that stays keeps all its meta, except login secrets and values that hold the address of somebody else. Login secrets are never exported, also when a name here fits them |
| `public_authors` | `post_types => list, usermeta => list` | Only for a site that shows its authors: see [Authors](#authors). There is no default |
| `comment_types`, `commentmeta` | list | More types of comments and meta keys to export |
| `options` | list | The options to export, after cleaning |
| `disable_plugins` | list | Plugins to take off the list of active plugins, as `folder/*` |
| `emails_allowed` | list | Places where the check after the import accepts addresses, as `table.column` without the prefix. Use it only for a place that is public on the site |

### How the rules work

- The site file adds to the built-in rules and can override them.
- In a list, `*` stands for any text, and `{prefix}` for the table prefix. `!name` means: known and left out on purpose, so the report does not name it.
- An exact name wins over a name with `*`. Among exact names the last one wins, so the site file wins over the built-in rules. Among names with `*`, one with `!` wins.
- So write the exact name to export something that a built-in `!name_*` leaves out, and `!name` to leave out something that is built in.
- The names of tables, post types and taxonomies are written in full, without `*`.
- The reference of an ACF field (`_name`) follows the field `name`.
- A mistake stops the run before the server is asked: an unknown part, a rule that does not exist, meta keys for a post type that no rule exports, `*` alone, a condition that cannot be read. A misspelled table, key or column cannot be recognised there. It exports nothing, and the correct name appears in the report.

### Authors

A site that shows its authors names the author on each post and links to a page of the author. This page shows the name and the slug of the account, and often a text, a picture and links. Without a rule, every account gets an invented name and slug, and these links break. `public_authors` keeps what the site shows:

```php
'public_authors' => [
    'post_types' => ['post'],                   // the post types whose page names the author
    'usermeta' => ['description', 'facebook'],  // what the page of the author shows, when needed
],
```

- An author is the account in `post_author` of a published post of one of these post types. Only the status `publish` counts, not one from `post_statuses`. The post types must have the rule `content`. A post with terms of the taxonomy `author` has other authors, see below.
- An author keeps `display_name` and `user_nicename`. A name or a slug in which an address can be read, also an encoded one, is made up all the same. A slug that WordPress made from a login that is an address, such as `annaexample-com`, stays: the site shows it in the link to the author. Everything else is made up as for the other accounts: login, address, password, web page, and `nickname`, `first_name` and `last_name` unless `usermeta` names them.
- `usermeta` names the meta keys of these accounts, and of no other one. They are exported after cleaning, like settings. The built-in rules leave out `description` and social links such as `facebook`: write the exact name of what the page of the author shows. Sessions, application passwords, two-factor keys and other login secrets are never exported, also when a name with `*` fits them.
- An account in `keep_accounts` stays as it is. The report says how many accounts kept their public name or slug.

**PublishPress Authors** stores the authors as terms of the taxonomy `author`. The built-in rule for it is `fake`: an invented name and slug, and only the meta keys that link the term to an account. On a site that shows these authors, write:

```php
'taxonomies' => ['author' => 'keep'],
'termmeta' => ['author' => ['description', 'avatar']],
```

- A post with author terms shows these terms, not `post_author`: the plugin puts any account there, for a guest author too. So the authors of such a post are the accounts that its terms name in their meta `user_id`, and `post_author` does not count. A guest author has no account. This is so with `keep` and `fake`. With `skip`, for example when the plugin is gone and its terms are left, `post_author` counts.
- With `keep` and `public_authors`, an author term stays unchanged only when it belongs to a published post of a post type in `public_authors`. Every other author term is made up as with `fake`: an invented name and slug, an empty description, and of its meta only `user_id` and `user_id_*`.
- The term meta keys for all taxonomies (`*`) count too. The built-in rules for `author` leave out the address, the login, the web page, the private names and the picture (`!user_email*`, `!user_login*`, `!user_url*`, `!first_name*`, `!last_name*`, `!description`, `!job_title`, `!avatar*`). Write the exact name of what the page of the author shows, such as `description` or `avatar`. `user_email` and the rest stay out.
- A picture in `avatar` of an author term that stays counts as a file that the site shows.

### Tables

A table without a rule is not exported. `'structure'` makes the table without rows. Otherwise write the columns, with one space between them:

| Column | Meaning |
|---|---|
| `title` | exported unchanged |
| `note~` | exported without addresses and secrets |
| `!internal_note` | known, and exported empty |
| `post:museum_id` | exported, but the row only when the post with this ID is exported |

A column that the rule does not name is exported empty, and the report names it. The tables of WordPress itself have fixed rules: use `postmeta`, `options` and the other parts for them.

### Parts of a record

Some sites store a whole record in one serialized meta value, with public and private data in it. `postmeta_parts` names the parts that stay. Every other text becomes empty, every other number 0. Nothing is made up.

- The path has dots between the keys. `#` stands for a number and `*` for anything. The path behind `if` cannot have a `*`, and not more `#` than the part.
- `… if path=a|b` keeps the part only when the value is `a` or `b`. `!=` is the opposite, and does not look at upper and lower case or at spaces around the value. `*` is allowed in the value. Yes and no are `1` and `0`.
- `… if path in other.path` keeps the part only when the value is one of the values at the other path.
- A `#` in the path before `=`, `!=` or `in` means the same entry as the `#` in the part. So `rooms.#.note if rooms.#.id in open_rooms.#` decides for each room on its own.
- A part has at most one condition.
- **In doubt the part goes:** when the value that decides is not in the record, or is empty, the part is emptied, also with `!=`. A record that cannot be read becomes empty.

What stays here stays as it is, also an email address or a phone number.

## What is not known is left out

A table, column, post type, status, meta key, taxonomy or option that no rule names is **not exported**. The report lists it as `UNKNOWN` with the number of rows. Numbers in names are shown as `#`, and a name that holds an address is shown as `<email>`. Such a name is never exported, also when a rule with `*` fits. A person's name in the name of a key or table cannot be recognised: it stays readable in the report, which is written on your machine, so do not pass the report on without a look.

Unknown options with only a switch, a number or a version have their own list in the report, because their values are harmless and you can decide faster. They are left out too: the name of an option can also say something about a person.

Review the list once per site, and again when the site gets a new plugin:

1. Write it to a file. This does not touch the local database: `vendor/bin/wp-clean-export export --ssh=… --path=… --out=clean.sql --report=report.txt`.
2. Start with the post types, taxonomies and tables. Then run the command again: the meta keys of a new post type are in the report only now.
3. For each name find out what it holds: read the code of the theme or plugin that writes it, not the name alone. Then decide with the rule below.
4. Write a name that the site needs into the site file. Write a name that must not be exported with `!`, or with `skip` or `'structure'`. Then the report gets shorter, and a new name is easy to see.
5. When you do not know what a name holds, leave it. It stays in the report and out of the copy.
6. When a picture or a download is missing on a page, look for its ID in the list of files that are left out. When the site needs the file, detach it from its post in the media library of the site: a file without a post is always exported. When a setting does not work, look for its name in the list of emptied values.

**The rule for what may stay: data that the site shows to every visitor may stay. Data that is not shown publicly must go. In doubt it goes.**

- Public means that a visitor without a login can see it: on a page, in a list, a map, the search or the public JSON (`/wp-json/`). Read it in the theme, then look at the public site. That a post is published is not enough: its fields can hold more than its page shows.
- Decide per record, not only per field name. A field that some records show and others hide needs a condition in `postmeta_parts`. When the data in the record does not decide it, leave the field out and say so in a comment.
- The rule is for published content. Settings, accounts, comments and form entries are cleaned as before, also when a part of them is public. The only exception is the public name of an author, see [Authors](#authors).

Then open the site with its theme and plugins active, also one page of each type. **A plugin or theme can stop a page when a setting or field is missing.** A test with WP-CLI without plugins does not show it. The error log names the place, and the report names the setting.

## Look for names (optional)

`--redact=DIR` also looks for names of people in the texts of settings and forms, with the Desert Ant Redact model on this machine. `DIR` is a folder that has `@desert-ant-labs/redact` in its `node_modules`. It needs Node.js.

A hit is only a hint, with many false ones: check the place by hand. It never stops an import. The model gives no error when it cannot work, for example in a sandbox, so it has to find an invented name before and after each run; if it does not, you see a warning. The text stays on this machine. According to the vendor, the library reports to them that it was loaded, without content.

## What this does not protect against

- **Published content is not changed.** A name, an address or a phone number that is public on the site is also in the copy. "Public" is the state of the database that you export: what was taken off the site later is still in an older copy.
- **Names and phone numbers in free text of settings** can stay, for example in the text of an automatic mail or in the title of a form. Rules remove email addresses and keys there, but do not recognise a name or a phone number. The same is true for the photo fields of a picture.
- **A wrong rule.** When a site file keeps a key that holds personal data without an address, the check does not see it. The check finds email addresses, accounts that are not invented, and login secrets.
- **An address in a form that the search does not know.** Addresses with HTML, URL or JavaScript encoding are found. These are not: `anna (at) example.com`, an address with HTML tags in it, base64, a CSS escape (`anna\40 example.com`), quoted-printable (`anna=40example.com`), and more than five rounds of URL encoding. Some plugins store settings as base64: look at such an option before you add it to the site file.
- **Files.** The tool copies the database only. Uploads can hold personal data too.
- **Access to the server.** Who can log in to the server can still read everything there.
- **Mail settings outside the database.** Mail settings in `.env` or `wp-config.php` are not changed. Use local ones.

It does not support multisite. Tables that are not InnoDB are exported, but are not part of the consistent snapshot. A dump from MySQL 8 can name a collation that an older MariaDB does not know; the import then stops.

## After the import

1. Before anything opens the site, make sure that mail goes to a local mail catcher and switch off the plugins that only production needs: `wp plugin deactivate … --skip-plugins --skip-themes`. Keep Borlabs Cookie active until step 2 is done when you want to use it locally.
2. The site address is still the one of production: run `wp search-replace`. It changes the settings of Borlabs Cookie only while that plugin is active.
3. Licence keys, captcha keys and keys of other services are empty. A form with a captcha does not work until you enter a test key, and ShopWP shows no products until you connect it to a shop. WP Rocket stops every page when `WP_ROCKET_EMAIL` is read from the environment and empty: set any invented address.
4. Indexes that plugins build (Yoast, Relevanssi, Search & Filter) are empty: rebuild the ones you need. For Search & Filter Pro, whose lists stay empty until then: `wp eval-file - < vendor/kaiseki/wp-clean-export/after-import/search-filter-index.php`. Yoast refuses this outside production. For one run you can allow it: `wp yoast index --reindex --skip-confirmation --exec='WP_CLI::add_wp_hook("Yoast\\WP\\SEO\\should_index_indexables", "__return_true");'`

## Development

```bash
composer install
composer check   # check-deps, cs-check, phpstan, phpunit
```

[server/export.php](server/export.php) is the part that runs on the server. It must stay one file that needs nothing else, and valid for PHP 8.1: `composer phpstan` checks it against that version.

The integration tests run the whole path on an invented site, with a fake `ssh` and the WP-CLI from `vendor/`. They need a MySQL or MariaDB server only for tests, with a user who may do everything, and are skipped without one. They make and drop the databases `wpce_test_src` and `wpce_test_dst`:

```bash
WPCE_TEST_HOST=127.0.0.1:3306 WPCE_TEST_USER=root WPCE_TEST_PASSWORD=root composer phpunit
```

Before a release, run them also on a server that was started with `--character-set-server=latin1`.

Tests use invented data only. Rules, names and data of a real site do not belong in this repository.

## License

MIT — see [LICENSE](LICENSE).
