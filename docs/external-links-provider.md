<!--
SPDX-FileCopyrightText: 2026 Thomas Vincent
SPDX-License-Identifier: GPL-2.0-or-later
-->

# External links provider

The `spec.external_links` domain reconciles Cacti's `external_links` table.
Each item is identified by its `contentFile` value and supports `title`,
`style`, optional `extendedStyle`, `enabled`, `sortOrder`, and nullable
`refresh` values. The supported styles are `TAB`, `CONSOLE`, `FRONT`, and
`FRONTTOP`. To remove live links absent from the manifest, request pruning
when planning and applying. Use the hash from the reviewed plan.

```sh
php plugins/casc/cli/casc.php plan --file=cacti-config.yaml --prune=external_links
php plugins/casc/cli/casc.php apply --file=cacti-config.yaml --prune=external_links --confirm="$PLAN_HASH"
```

PHP callers pass `['prune' => ['external_links']]` in the options argument
to both `CascService::plan()` and `CascService::apply()`.

`contentFile` may be a relative file under Cacti's `include/content` directory,
or an HTTP(S) URL. Relative paths cannot be absolute, contain backslashes, or
traverse parent directories. URLs cannot contain embedded credentials. HTTP
URLs are accepted for compatibility, but planning reports a warning and HTTPS
is preferred when available. The provider manages link metadata; it does not
download remote content or verify that local content files exist.

Example:

```yaml
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  external_links:
    - contentFile: status/overview.php
      title: Status
      style: CONSOLE
      enabled: true
      sortOrder: 10
      refresh: 60
```
