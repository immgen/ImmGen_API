# Deploying the ImmGen API (PHP) on rstats.immgen.org

The bundle `immgen-api-php-<version>.zip` holds everything the server needs: no Composer, no build step.
Paths below are those of rstats.immgen.org: the site lives under `/n/www/rstats.immgen.org/`, web root `docroot/`.

## 1. Copy and unpack (outside the web root)

```bash
scp immgen-api-php-1.1.0.zip ly82@o2.hms.harvard.edu:~/
```

On the server:

```bash
mkdir -p /n/www/rstats.immgen.org/immgen-api && cd /n/www/rstats.immgen.org/immgen-api && unzip ~/immgen-api-php-1.1.0.zip
```

## 2. Configure

```bash
cp config.example.php config.php && chmod 640 config.php && nano config.php
```

* `db`: the same host and database as `get_data.php`. Use a **read-only** MySQL account if one can be
  created, since the API only runs `SELECT`. If the password is being rotated, put the new one here.
* `resources_dir`: the browser's `GeneConstellation/resources` folder, e.g.
  `/n/www/rstats.immgen.org/docroot/GeneConstellation/resources`.
* `skyline_resources_dir`: the Skyline page's `resources` folder (population trees and gene lists), e.g.
  `/n/www/rstats.immgen.org/docroot/Skyline/resources`. Needed by `/v1/skyline`.
* `base_url`: `https://rstats.immgen.org`

`config.php` must be readable by the web server user, but it sits outside the web root so it is never served.

```bash
mkdir -p cache && chmod 775 cache
```

The web server user (often `apache`) needs write access to `cache/`. If it is not in your group, ask
the admins, or leave it: the API still works, just slower, because it rebuilds the gene index on each request.

## 3. Check against the real database (before going live)

```bash
php tools/check_deployment.php
```

This runs only `SELECT`s. It checks PHP extensions, the config, every table, the column layout, Cd28's
constellation (partners, order and correlations, against the live browser), every population column,
the Cd28 gene card, the gene catalogue and PNG/PDF rendering. Every line should be `OK` (or `INFO`).
`WARN` on `.png` means GD, FreeType or a font is missing (see the `gd` and font lines); SVG and PDF still work. Send me the output if anything fails.

## 4. Publish at /api

Option A, a symlink (needs `Options FollowSymLinks`, which is usually on):

```bash
ln -s /n/www/rstats.immgen.org/immgen-api/public /n/www/rstats.immgen.org/docroot/api
```

Option B, if symlinks aren't allowed: copy `public/index.php` and `public/.htaccess` into
`docroot/api/`, then change the `require` line in that `index.php` to the absolute path
`/n/www/rstats.immgen.org/immgen-api/src/bootstrap.php`.

If the routes 404 under an Apache `Alias`, uncomment `RewriteBase /api` in `.htaccess`.

## 5. Verify

Open https://rstats.immgen.org/api/v1/gene-constellation/datasets and https://rstats.immgen.org/api/v1/docs, then
(from a machine with the API folder):

```bash
python tools/check_live_api.py https://rstats.immgen.org/api
```

This compares ten constellations, the Cd28 gene card, caching, TSV/SVG/PNG/PDF and errors with the
live browser.

## Updating later

Unzip a new bundle over `immgen-api/` (`unzip -o`). `config.php` and `cache/` are never part of the bundle, so they are kept.

### 1.3.0 -> 1.4.0 (RNA-seq Skyline)

Adds `/api/v1/skyline...`, the API for the RNA-seq Skyline (https://rstats.immgen.org/Skyline/skyline.html): its five
data groups, population sets (reference, all, the cell-type / organ / cytokine groups of the page's trees), populations,
expression of one gene (JSON or `format=tsv`) or a batch (up to 500 genes, JSON or a TSV matrix), and the skyline chart
(`/expression-charts/{symbol}?format=svg|png|pdf&scale=linear|log10&range=local|global`). Nothing existing changes,
except that PDF figures now carry their SVG title as the PDF title.

1. `unzip -o immgen-api-php-1.4.0.zip` in `immgen-api/`.
2. In `config.php`, add `'skyline_resources_dir' => '/n/www/rstats.immgen.org/docroot/Skyline/resources',`.
   It reads the same tables as `Skyline/get_data.php` with the same `db` settings (SELECT only).
3. `php tools/check_deployment.php` - the new section 11 checks the resource files, every Skyline table, the
   population counts, that each population has a column in its expression table, and times a Cd19 lookup.
   It also suggests an index on `Gene_Symbol` where one is missing.
4. From a machine with the API folder: `python tools/check_live_api.py https://rstats.immgen.org/api`. It now
   compares six Skyline cases with the page's own `get_data.php` (populations, order, values, bar colours, max).
5. The gene index cache file is renamed, and Skyline gets a second one (shared catalogue + Skyline gene lists), so the
   first requests after the update are slower. `/genes` answers are unchanged.

Locally (any PHP >= 8.1 with pdo_sqlite): `IMMGEN_CONFIG=php/tests/config.test.php php php/tests/skyline_test.php`.
The Skyline tables in `tests/testdb.sqlite` are built from the live page by `python tools/build_skyline_testdb.py`.

### 1.2.0 -> 1.3.0 (ImmGen Datasets catalogue)

Adds `/api/v1/datasets...`, the API for the ImmGen Datasets page (https://rstats.immgen.org/DataPage/): the series
table, one series, its files (with a `/download` redirect), samples and publications.

**Breaking change:** tables now use `format=tsv` (default `json`), as `/genes` already did. The live
`/gene-constellation/datasets/{id}/constellations/{symbol}.tsv` is removed: it returns 404 (type `not-found`, with a
`use` link to `.../constellations/{symbol}?format=tsv`). Scripts that download `Cd28.tsv` must switch to `Cd28?format=tsv`.
The figures move the same way: `.../constellations/{symbol}.svg`, `.png` and `.pdf` are removed (404 with a `use` link) in
favour of `.../constellation-charts/{symbol}?format=svg` (default), `png` or `pdf`, with the same `zoom` and `dpi`.
Everything else that exists today is unchanged.

1. `unzip -o immgen-api-php-1.3.0.zip` in `immgen-api/`. The bundle now has `data/datasets_manifest.json`.
2. No config change: it reads table `ImmGen_datasets` with the same `db` settings (SELECT only).
3. `php tools/check_deployment.php` - the new section 10 checks the table layout (19 columns, accession second)
   and that the manifest covers every row.
4. From a machine with the API folder: `python tools/check_live_api.py https://rstats.immgen.org/api`. It also
   compares `/v1/datasets` with the DataPage's own table.

When a series is added to `ImmGen_datasets` or a file on sharehost changes, rebuild the manifest
(`python tools/build_datasets_manifest.py --checksums`, about 1 GB of downloads for the checksums), bump the
version, and redeploy.

### 1.1.1 -> 1.2.0 (URL change)

Gene Constellation moves under its own namespace, like Skyline (`/skyline/...`) and Chromatin
(`/chromatin/...`). `/v1/datasets` is left free for the ImmGen Datasets catalogue (GEO series).

| Before | After |
|---|---|
| `/api/v1/datasets` | `/api/v1/gene-constellation/datasets` |
| `/api/v1/datasets/{id}/...` (population sets, constellations, figures, batch) | `/api/v1/gene-constellation/datasets/{id}/...` |
| `/api/v1/genes...` | unchanged (shared by every app) |

The old paths return 404. Just `unzip -o immgen-api-php-1.2.0.zip`; no config change.

### 1.1.0 -> 1.1.1

PNG resolution is capped at 400 dpi (3333 x 3583 px). The server's PHP does not let the API raise its
128 MB memory limit, so larger PNGs failed with a blank 500. Above the cap the API now answers with
a clear 422; the vector `.pdf` is the right format for print. Just `unzip -o immgen-api-php-1.1.1.zip`.

### 1.0.0 -> 1.1.0 (built-in PNG/PDF figures)

1.1.0 draws PNG and PDF itself, so the server needs neither `rsvg-convert` nor Imagick. PDF is
written in pure PHP, as vector graphics with standard Helvetica. PNG uses PHP's GD extension and a
TrueType font from `/usr/share/fonts`.

1. `unzip -o immgen-api-php-1.1.0.zip` in `immgen-api/`.
2. In `config.php`, set `'svg_converter' => [],`. The 1.0.0 template pointed to `rsvg-convert`,
   which isn't installed; leaving it would work, but log a failed attempt for every figure.
3. Re-run the web check page (`tools/webcheck.php`, as before) and look at the `gd`, `GD FreeType` and
   "TrueType fonts" lines. If no font is found, point `figure_fonts` in `config.php` at any `.ttf`
   regular/bold pair the web server can read.
