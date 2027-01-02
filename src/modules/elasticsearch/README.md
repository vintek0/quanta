# Faceted search for public pages

Opt in by setting QUANTA_ES_URL. With no URL both Qtags return empty
strings. No client library, JavaScript or change to the main stack is needed.
This implementation targets small Quanta sites (up to 2,000 page directories).

## Try it on a development site

Run from the repository root with PHP 8.5 and ext-curl. Use a disposable
local password in the environment, never a production credential.

```sh
export QUANTA_ES_URL=http://127.0.0.1:9200
export QUANTA_ES_USER=elastic
export QUANTA_ES_PASSWORD="$(openssl rand -hex 24)"
export QUANTA_ES_FACETS=search_topic
docker compose -f src/modules/elasticsearch/compose.yaml up -d
php src/modules/elasticsearch/tests/search.php
# Once the local node is ready, exercise a separate test alias:
php src/modules/elasticsearch/tests/search.php --local
```

The local test writes to the alias for quanta-search-test.invalid/en
and leaves it empty. The Compose service uses HTTP on loopback for a
host-based PHP process. Only use it for development. With containerized
PHP or a hosted cluster, supply a reachable HTTPS origin with a trusted
certificate. Use separate credentials for the web reader and cron writer.
The reader needs search access. The writer must be able to inspect and
swap aliases, create, index, refresh and retire its own generations.
Reserve the quanta-pages- prefix for this module. Do not expose the
cluster or put secrets under the document root.

Set the URL and facet list in both the PHP worker and cron environments.
For PHP-FPM, explicitly pass the four environment variables to the pool.
On existing installs invalidate the generated static/tmp/<host>/class_map.dat
once during deployment so Quanta discovers the new classes on boot.

```sh
php doctor example.org search-index
```

Run as the site owner. An example crontab with the same configuration:

```cron
*/15 * * * * cd /srv/quanta && php doctor example.org search-index
```

Run one scheduler per site. The CLI holds a local site lock. Each enabled
language gets a separate alias derived from host and language. A rebuild
loads into a fresh generation in batches of 100. A successful refresh
precedes a single alias swap and only then is the previous index retired.
A failed bulk discards the incomplete generation. If a swap times out,
inspect the alias before cleaning up any orphaned index. Empty snapshots
intentionally replace the previous contents.

## Template

```html
<aside>[FACETS:section] [FACETS:year] [FACETS:search_topic]</aside>
<main>[RESULTS]</main>
```

For example, a page under pages/work/atlas with this data_en.json
appears in Work (slug work), 2025 and both topic buckets:

```json
{
  "status": "node-status-published",
  "permissions": {"node_view": "anonymous"},
  "title": "North Sea atlas",
  "teaser": "A collection of hand-drawn maps.",
  "timestamp": 1735819200,
  "search_topic": ["Maps", "Travel"]
}
```

Try ?es_q=atlas&es_section=work&es_search_topic=Maps on the search page.
Select one value per field. Other fields keep narrowing the results.
Each facet shows up to 30 alternatives under the other filters. An active
selection stays visible even at zero. Search ranks the title above the
teaser. Pagination uses es_page and resets when a filter changes.

## Scope and trade-offs

* The module visits active, non-symlink page directories only. It reads the
  requested translation with neutral fallback via the site's database.
  Only explicit published status and explicit anonymous view access qualify.
  Inherited grants are intentionally skipped. Set search_exclude to true to
  omit a page. Sites with additional custom access rules should adapt the
  projection before enabling the module.
* Only public titles, teasers, slug, top-level section, UTC year and
  explicitly configured public search_ fields enter the index. Use plain
  text for these fields. Up to eight extra fields can be configured as
  comma-separated names, each with up to twenty values. Bodies, accounts
  and templates are never indexed.
* The first search tag reads the current public projection once per request.
  A content-derived ID filter applies before hits and aggregations. Revoking
  access or editing indexed fields invalidates the old entry on the next
  request. New versions appear after the next rebuild. Old data may remain
  on the private cluster until that rebuild. Avoid shared HTML caching for
  search pages. This extra directory walk favours freshness over scale.
* Search errors return a generic status instead of cluster details. The
  offline test covers projection, query shape, escaping, pagination and
  failed rebuilds. The optional local test checks real filtering, alternative
  counts, revoked content and replacement with an empty index.
