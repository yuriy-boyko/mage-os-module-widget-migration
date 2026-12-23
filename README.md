# MageOS_WidgetMigration

A console command that converts `{{widget}}` directives stored in Page Builder **text** elements into
**CMS Widget** elements (`data-content-type="widget"`), with a database backup and a restore for every change.

A second command converts the **preview options** in `etc/widget.xml` files from the syntax of
`mage-os/module-page-builder-widget` 1.x to that of 2.0: see [Converting widget.xml preview options](#converting-widgetxml-preview-options).

Why: a widget inside a Page Builder text element renders on the storefront, but the stage shows only a label with the
widget's name. A CMS Widget element shows the widget's stage preview (see
`mage-os/module-page-builder-widget`) and is edited with the widget's options form. This module moves existing
content to that format in bulk, without retyping anything.

- **Dry run by default.** Nothing is written without `--apply`.
- **Widget values are never changed.** The HTML around a directive changes, and the directive is HTML-encoded once, as
  Page Builder stores it in a widget element.
- **Safe to run twice.** Content that is already converted is not touched again.
- **Every change is backed up** and can be undone, per run or per item.

## Contents

- [Requirements and installation](#requirements-and-installation)
- [Quick start](#quick-start)
- [What it covers](#what-it-covers)
- [What gets converted](#what-gets-converted)
- [Command reference](#command-reference)
- [Converting widget.xml preview options](#converting-widgetxml-preview-options)
- [Backup and restore](#backup-and-restore)
- [Side effects and caches](#side-effects-and-caches)
- [Recommended workflow](#recommended-workflow)
- [Architecture (for developers and AI agents)](#architecture-for-developers-and-ai-agents)
- [Tests](#tests)
- [Limitations](#limitations)
- [Troubleshooting](#troubleshooting)

## Requirements and installation

- Magento 2.4.x with `Magento_Cms`, `Magento_Catalog` and `Magento_PageBuilder`, PHP 8.1 or later.
- `mage-os/module-page-builder-widget` **2.0 or later** is not required by the code, but needed in practice: it
  provides the CMS Widget element and its preview, and decodes the directive on the storefront. Without it, or with
  1.x, values with `&`, `"`, `<` or `>` are shown escaped twice in converted elements.

```bash
bin/magento setup:upgrade        # creates the table mageos_widget_migration_backup
bin/magento setup:di:compile     # production mode, or developer mode when DI was compiled before (see Troubleshooting)
bin/magento cache:flush
```

Without `setup:upgrade` the command fails on its first `--apply` (the backup insert fails and the transaction rolls
back, so no content is changed).

## Quick start

```bash
bin/magento mageos:widget:migrate-to-elements                                   # dry run, everything
bin/magento mageos:widget:migrate-to-elements --type=cms_block --id=152         # dry run, one block
bin/magento mageos:widget:migrate-to-elements --type=cms_block --id=152 --apply # migrate it
bin/magento mageos:widget:migrate-to-elements --restore=<run_id>                # undo a run
bin/magento mageos:widget:migrate-to-elements --split-text                      # dry run, also split mixed text elements
```

An `--apply` run prints its **run ID** and the matching undo command. Keep the run ID: it is needed to restore.

## What it covers

| `--type` | Entity | Field read and written | Scope |
| --- | --- | --- | --- |
| `cms_page` | CMS pages (`cms_page`) | `content` | All pages, every store assignment |
| `cms_block` | CMS blocks (`cms_block`) | `content` | All blocks |
| `catalog_category` | Category descriptions | `description` attribute only | Each store view that has its own value (store 0 is the default value) |

Without `--type` all three are processed. `--id` is optional, but **needs `--type`**: the same ID exists in pages, blocks and
categories, so the command refuses `--id` alone. Without `--id` every item of the chosen type is checked.

Not covered: products, other category attributes (`meta_description`, `landing_page`, custom ones), email templates,
widget instances, layout XML. Adding an entity means a new type in `ContentStorage` (see Architecture).

## What gets converted

The command looks for Page Builder **text** elements whose only content is one or more widget directives, optionally
wrapped in one `<div>` or `<p>`, and replaces each element with one **widget** element per directive.

Before (a text element holding two directives):

```html
<div data-content-type="row" ...>
    <div data-content-type="text" data-appearance="default" data-element="main"><div>{{widget type="Vendor\Module\Block\One" ...}}{{widget type="Vendor\Module\Block\Two" ...}}</div></div>
</div>
```

After (same row, one element per directive):

```html
<div data-content-type="row" ...>
    <div data-content-type="widget" data-appearance="default" data-element="main">{{widget type="Vendor\Module\Block\One" ...}}</div>
<div data-content-type="widget" data-appearance="default" data-element="main">{{widget type="Vendor\Module\Block\Two" ...}}</div>
</div>
```

This is the markup Page Builder itself writes for a CMS Widget element, so the result opens in the stage as one
element per widget.

**Left alone, and counted in the "Directives left as is" column:**

| Case | Why |
| --- | --- |
| A text element with other content next to a directive (`<div>Intro {{widget ...}}</div>`), also only blank paragraphs | Converting would move the text or change the spacing. `--split-text` handles directives in a paragraph of their own (see [below](#splitting-mixed-text-elements)); otherwise split the text from the widget in Page Builder. |
| A text element with extra attributes (`data-pb-style`, custom appearance) | It has its own styling (padding, margins, background) that a widget element would drop. |
| A directive that is not inside a Page Builder element (plain WYSIWYG or raw HTML) | There is no element to convert. The page would have to be rebuilt in Page Builder first. |
| A directive in an HTML Code element (`data-content-type="html"`) | Same: not a text element. |

Items with only skipped directives show as `unchanged` in the report. They are listed so they can be reviewed.

### Splitting mixed text elements

With `--split-text` the command also converts text elements that hold more than directives, the usual result of adding
several widgets to one text element with "Insert Widget". It works the same for CMS pages, CMS blocks and category
descriptions (every store view), and with `--type`, `--id`, `--apply`, backups and `--restore`. Without the option
nothing changes in what is converted.

Before:

```html
<div data-content-type="text" data-appearance="default" data-element="main"><h2>Our brands</h2>
<p>{{widget type="Vendor\Module\Block\One" ...}}</p>
<p>&nbsp;</p>
<p>&nbsp;</p>
<p>{{widget type="Vendor\Module\Block\Two" ...}}</p></div>
```

After:

```html
<div data-content-type="text" data-appearance="default" data-element="main"><h2>Our brands</h2></div>
<div data-content-type="widget" data-appearance="default" data-element="main">{{widget type="Vendor\Module\Block\One" ...}}</div>
<div data-content-type="widget" data-appearance="default" data-element="main">{{widget type="Vendor\Module\Block\Two" ...}}</div>
```

- A `<p>` or `<div>` at the top level of the text element that holds only directives becomes one widget element per
  directive.
- Other content stays as it is, in text elements of its own, in the same order.
- **Blank paragraphs (`<p>&nbsp;</p>`) between, before and after the widgets are dropped.** They are often used as
  spacing, so the widgets can move closer together on the storefront: check the page, and set margins on the elements
  in Page Builder where needed. Blank paragraphs next to other content are kept with it.
- Still left alone: a directive in the same paragraph as text, or nested in other markup; a wrapper with attributes
  (`style`, `class`, an `id` of your own; only an ID generated by Page Builder that nothing in the content uses is
  dropped); text elements with their own styling; content whose tags don't match.

Try it on one item first:

```bash
bin/magento mageos:widget:migrate-to-elements --split-text --type=cms_page --id=155
bin/magento mageos:widget:migrate-to-elements --split-text --type=cms_page --id=155 --apply
bin/magento mageos:widget:migrate-to-elements --split-text --type=catalog_category          # all category descriptions
```

Checking the result: after `--apply`, run the command again without `--apply`. A fully converted item no longer
appears in the report.

## Command reference

`bin/magento mageos:widget:migrate-to-elements [options]`

| Option | Meaning |
| --- | --- |
| `--type=cms_page\|cms_block\|catalog_category` | Process only this type (one value; default all three). Run twice for two types. |
| `--id=N` | Only this ID. Repeatable: `--id=149 --id=150`. Needs `--type`. Must be a positive integer: anything else (`abc`, `0`, `-3`, empty) is rejected, never read as "no filter". |
| `--apply` | Write the changes. Without it the command only reports. |
| `--split-text` | Also convert text elements that hold widgets next to other content or blank paragraphs: see [Splitting mixed text elements](#splitting-mixed-text-elements). Only for a migration (not with `--restore`, `--list-backups` or `--purge-backups`). |
| `--restore=RUN_ID` | Put back the content saved by that run. Combine with `--type` and `--id` to restore only some items. |
| `--list-backups` | List the runs that have backups (run ID, number of items, date). |
| `--purge-backups=RUN_ID\|all` | Delete the backups of one run, or of all runs. `all` also needs `--force`. |
| `--force` | Confirms `--purge-backups=all`. |

The report table has the columns Type, ID, Store, Identifier (page or block identifier, category name), Status,
Elements created, Directives left as is, Message.

| Status | Meaning |
| --- | --- |
| `changed` | Converted (or would be, in a dry run). |
| `unchanged` | Nothing could be converted; some directives were left as is. |
| `error` | The item could not be saved. The backup and the change were rolled back; the message has the reason. |
| `restored` | (restore) The original content was put back. |
| `modified since migration` | (restore) The content was edited after the migration, so it was not touched. |
| `missing` | (restore) The page, block or category no longer exists. |
| `edited during run` | Someone saved the item between the command reading it and writing it. Nothing was written; run the command again. |

The exit code is 1 if any item has the status `error` or the options are invalid, otherwise 0.

`--restore`, `--list-backups`, `--purge-backups` and `--apply` exclude each other (the command fails instead of
picking one). `--list-backups` and `--purge-backups` do not accept `--type` or `--id`. Values from the database
(identifiers, names, error messages) are printed with control characters removed and console formatting tags escaped.

## Converting widget.xml preview options

`bin/magento mageos:widget:migrate-preview-config [--module=Vendor_Module] [--apply]`

For developers. Page Builder Widget 1.x read the preview options from its own elements; 2.0 reads them from a hidden
`pagebuilder_preview` parameter and ignores the old elements.

| 1.x element | Item in `pagebuilder_preview` |
| --- | --- |
| `<previewTemplates>` | `templates` |
| `<previewBlock>` | `block` |
| `<previewBlockArguments>`, type `string` / `object` | `arguments` / `objects` |
| `<previewCss>`, `<previewJs>` | `css`, `js` |

The schema of the file is set to Magento's own (`Magento_Widget:etc/widget.xsd`). Only the converted parts of the file
change, and the result is checked against Magento's schema before it is written.

| Option | Meaning |
| --- | --- |
| `--apply` | Write the files. Without it the command only reports. Needs Page Builder Widget 2.0 or later. |
| `--module=Vendor_Module` | Only this module (repeatable). Default: every installed module and theme. |

- **Files in `vendor/` are never written**, only reported (`in vendor`): change them in the package's repository. A
  package symlinked from outside `vendor/` is written.
- **There is no backup**: commit first, then review with `git diff`.
- References to the preview templates, blocks and styles that 1.x shipped and 2.0 removed are left out and listed:
  those widgets are previewed with their real templates.
- A widget with both syntaxes, or an argument of another type, is not converted: the file gets the status `error`.

**To do by hand** (the command lists what it finds under "To check by hand"): 1.x rendered previews in the admin, 2.0
renders them on the storefront. Preview templates, CSS and JS in `view/adminhtml` must move to `view/frontend` and work
there; admin blocks need a frontend class. Often the real template previews well and the option can be deleted. Also
remove `getChildHtml('previewAssets')` from the templates, and allow `^2.0` of `mage-os/module-page-builder-widget` in
the module's `composer.json`. The checks look at files and classes only, open the stage to see the result.

## Backup and restore

Before an item is changed, its original content is written to the table `mageos_widget_migration_backup`. The backup
row and the new content are saved in **one database transaction**: either both are written or neither.

| Column | Content |
| --- | --- |
| `backup_id` | Primary key |
| `run_id` | UUID of the `--apply` run; all items of one run share it |
| `entity_type` | `cms_page`, `cms_block` or `catalog_category` |
| `entity_id` | Page, block or category ID |
| `store_id` | Store view of the value (0 for pages, blocks and default category values) |
| `content` | The full original content |
| `migrated_hash` | `sha256` of the content the migration wrote |
| `created_at` | Time of the backup |

**Restore** (`--restore=RUN_ID`) writes `content` back, but only if the item's current content still hashes to
`migrated_hash`. An item edited since the migration (or already restored) is skipped with the status
`modified since migration`, so a restore never overwrites newer work. To restore one item:

```bash
bin/magento mageos:widget:migrate-to-elements --restore=<run_id> --type=cms_block --id=152
```

Restoring does not delete the backup row. Delete backups with `--purge-backups` when they are no longer needed.

The run ID is the only key for a restore: `--list-backups` shows runs, not the items inside. Note the run IDs that
`--apply` prints, or query the table (`SELECT run_id, entity_type, entity_id, store_id FROM mageos_widget_migration_backup`).

This backup is not a replacement for a database backup. Take a dump before the first `--apply` on a real
environment.

## Side effects and caches

Content is saved through the models and resource models of the entity (`Page`, `Block`, `Category`), not with SQL, so
saving behaves as in the admin: the model's cache tags are cleaned, the `clean_cache_by_tags` event runs (full page
cache), and for categories the usual category save plugins and observers run (URL rewrites, indexers). Saving many
categories therefore takes time and may mark indexers as invalid or schedule updates; check `bin/magento indexer:status`
after a large category run.

Update-by-schedule indexers are processed by cron as usual.

**A category save normalizes the category's other attribute rows, and `--restore` does not undo that.** Magento's own
save deletes attribute rows whose value is `NULL` (the same as having no row) and adds rows for attributes with a
default (for example `exclude_from_llms = 0`). Observed on a test category: 11 `NULL` rows removed, 1 default row
added, no value changed. Restore puts the description back exactly, but not these rows. Pages and blocks have no such
effect.

## Recommended workflow

1. Take a database dump (`warden db dump` or the hosting snapshot).
2. Dry run for the whole type and read the report, especially "Directives left as is".
3. Apply on one or two representative items (`--id=...`), open them in Page Builder and on the storefront.
4. Apply the rest, one type at a time (`--type=cms_block --apply`, then pages, then categories).
5. Re-run without `--apply`: converted items disappear from the report. For what is left, try a dry run with
   `--split-text`; the rest needs a manual fix.
6. When satisfied, `--purge-backups=all`, or keep them for a while.

## Architecture (for developers and AI agents)

```
registration.php, composer.json, etc/module.xml        module setup (sequence: Magento_Cms, Magento_Catalog, Magento_PageBuilder)
etc/di.xml                                             registers the command in Magento\Framework\Console\CommandList
etc/db_schema.xml, db_schema_whitelist.json            table mageos_widget_migration_backup
Console/Command/MigrateWidgetsCommand.php              options, output tables, exit code; no business logic
Console/Command/MigratePreviewConfigCommand.php        the same for the widget.xml conversion
Model/PreviewConfig/XmlConverter.php                   pure string conversion of a widget.xml (no Magento dependencies)
Model/PreviewConfig/Migrator.php                       finds, validates and writes the widget.xml files
Model/PreviewConfig/AssetChecker.php                   finds preview files and classes that still belong to the admin
Model/Migrator.php                                     migrate() and restore(); one transaction per item
Model/ContentConverter.php                             pure string conversion (no Magento dependencies): convert(string): ConversionResult
Model/ConversionResult.php                             new content, converted count, skipped count
Model/ContentStorage.php                               list, load, read, write and save pages, blocks, category descriptions
Model/BackupRepository.php                             insert, read, list and delete rows of the backup table
Test/Unit/...                                         PHPUnit tests: converter, Migrator, BackupRepository, command
```

Flow of `--apply`: `Migrator::migrate()` asks `ContentStorage::getItems()` for the ID and store pairs of a type, loads
each item, runs `ContentConverter::convert()` on its content, and if something changed, opens a transaction, inserts
the backup row, sets the new content, saves through the model, commits (any exception rolls back, the item gets the
status `error`, the run continues with the next item).

Design decisions to keep:

- **The converter stays pure.** It takes and returns strings, so it can be tested without Magento. The regular
  expression only matches a text element with exactly `data-appearance="default" data-element="main"` and no other
  attributes, and a body that is only directives (each directive ends at the first `}}`, like Magento's own directive
  filter). Widening it risks dropping styling or text; add a test first.
- **`--split-text` parses the tags** of a text element (`parseNodes()`), with the directives replaced by placeholders,
  because their values may contain markup. When the tags don't match it changes nothing. It is an option, not the
  default, because dropping blank paragraphs changes the spacing on the storefront.
- **The directive is encoded once when it moves into a widget element.** A text element is rendered as stored; the
  directive of a widget element is decoded first (`PrepareWidgetElements` in Page Builder Widget 2.0). Without the
  encoding `title="5&quot; pipe"` would become `title="5" pipe"`, and `&lt;b&gt;` would become markup.
- **widget.xml files are edited as text**, by offsets, not saved with DOM, which would reformat the rest of the file.
- **The backup is written inside the same transaction as the change, after the row is locked and re-checked.**
- **Restore verifies `migrated_hash` first.** Do not remove this check.
- **Saves go through models**, never raw SQL, so caches and indexes follow.
- **The command only reports in dry-run mode**: no backup row, no save.

To add an entity type (for example product descriptions): add a `TYPE_*` constant to `ContentStorage::getTypes()`,
return its `{id, store}` pairs in `getItems()`, add a branch in `load()`, `getContent()`, `setContent()`, `getLabel()`
and `save()`, and extend the `--type` description. `Migrator`, `BackupRepository` and the command need no change
because they only use `type`, `id` and `store`.

## Tests

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/MageOS/WidgetMigration/Test/Unit
```

(inside `warden shell` for a Warden project). 77 unit tests:

- `ContentConverterTest`: single and multiple directives, `<div>`, `<p>` and bare wrappers, whitespace, mixed content,
  styled text elements, existing widget elements, idempotency; with `--split-text`: blank paragraphs, order of the
  other content, markup in directive values, wrappers with attributes, tags that don't match.
- `MigratorTest`: dry run writes nothing; apply order (begin, backup, save, commit) and the backup arguments including
  the store view; rollback on a failed save while the run continues; skipped-only and nothing-to-convert items;
  restore (unchanged, edited since, missing, type/id filters, unknown run).
- `MigrateWidgetsCommandTest`: invalid and missing `--id`/`--type`, conflicting modes, `--force` for purge, run ID and
  undo output, exit codes, and escaping of database values in the output.
- `PreviewConfig\XmlConverterTest`: every option, formatting kept, no parameters, single-line and Windows files, removed
  references, refused files.
- `PreviewConfig\MigratorTest`, `MigratePreviewConfigCommandTest`: dry run, `vendor/` never written, module filter,
  broken files, `--apply` refused without Page Builder Widget 2.0, exit codes.
- `BackupRepositoryTest`: the rows written, and the scope of purge and read. A
PHPUnit warning about an Allure config file is a project test-runner issue, not a failure of these tests.

The real database is not covered by automated tests (`ContentStorage` and the table were not unit tested). They were
checked by hand: on a temporary copy of a block (apply, re-run, restore after a manual edit is refused, restore is
byte-identical), and on a real category with values in 5 store views (every store view converted and restored
byte-identical, with the EAV normalization described above). Also checked by hand on Magento 2.4.9: a widget value with
quotes, `&` and tags renders the same before and after the migration and after a restore; and the preview options of a
widget.xml with 12 widgets are read back by Page Builder Widget 2.0 as declared. In the Page Builder stage (Hyvä theme),
converted widgets show their previews, a converted preview template, CSS file and argument are used, and a converted
widget can be edited and saved with the same storefront output.

## Limitations

- Only text elements with default attributes are converted, and without `--split-text` only those with no other content
  (see the table above).
- Only `data-content-type="text"` is handled, and only the `description` attribute of categories.
- Content converted with 0.1.0 has directives without the extra encoding. If widget values contain `&quot;`, `&lt;` or
  `&amp;`, restore that run (`--restore`) and migrate again; running the command again does not repair them.
- Widget directives are expected unescaped in the stored content, as Page Builder stores them.
- One `--type` per run.
- There is no lookup by item for a restore: the run ID is required.
- No confirmation prompt for `--apply`: the dry run is the check.
- Very large content can hit the PCRE backtrack limit; such an item is left unchanged and counted as skipped.
- Pages and blocks are processed regardless of their active state or store assignment.
- Magento Open Source and Mage-OS only: the category query uses `entity_id`, Adobe Commerce staging uses `row_id`.
- Backup and change are one transaction on the default database connection (not guaranteed with a split database).
- No run-level lock: do not run two `--apply` runs at once. Each item is protected on its own: before writing, its row is
  locked (`SELECT ... FOR UPDATE`) and compared with what was converted, so an edit made in the admin during a run is
  never overwritten (the item is reported as `edited during run`).

## Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| `There are no commands defined in the "mageos:widget" namespace` | Compiled DI is stale (production, or developer mode after `setup:di:compile`). Run `bin/magento setup:di:compile` and `cache:flush`. |
| `Table '...mageos_widget_migration_backup' doesn't exist` (status `error`) | Run `bin/magento setup:upgrade`. Nothing was changed. |
| `Too few arguments to function ...ContentStorage::__construct()` | Stale compiled DI after a code update: run `setup:di:compile`. |
| An item shows `unchanged` with "Directives left as is" above 0 | Mixed content, styled element, or no Page Builder element. Fix it by hand in Page Builder. |
| Restore says `modified since migration` | The item was edited after the migration. Restore by hand from the backup row's `content` column if wanted. |
| A converted page looks different in the stage | The widget's own stage preview is now used; check the widget's `etc/widget.xml` and preview options (see `mage-os/module-page-builder-widget`). |
