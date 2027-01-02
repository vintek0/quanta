<?php
namespace Quanta\Common;

if (PHP_SAPI !== 'cli') {
  exit;
}

require_once __DIR__ . '/../classes/Common/SearchPages.class.php';
require_once __DIR__ . '/../classes/Common/SearchIndex.class.php';
require_once __DIR__ . '/../classes/Common/FacetedSearch.class.php';

function check(bool $ok, string $case): void {
  if (!$ok) {
    throw new \RuntimeException($case);
  }
}

$fields = ['year', 'section', 'search_topic'];
$node = [
  'status' => 'node-status-published',
  'permissions' => ['node_view' => ['anonymous']],
  'title' => '<b>North</b> &amp; South',
  'teaser' => '[LINK:private] A map',
  'timestamp' => 1735819200,
  'search_topic' => ['Maps', 'Maps', 'Travel'],
  'body' => 'Not for the index',
];
$project = fn($data) => SearchPages::project($data, 'atlas', 'books', $fields);
$page = $project($node);
check($page['title'] === 'North & South' && $page['teaser'] === 'A map', 'plain text');
check(!isset($page['body']) && $page['facets']['search_topic'] === ['Maps', 'Travel'], 'field allowlist');
check($page['facets']['year'] === ['2025'], 'UTC year');
check(!$project(['permissions' => ['node_view' => 'admin']] + $node), 'restricted');
check(!$project(['permissions' => []] + $node), 'inherited');
check(!$project(['status' => 'node-status-draft'] + $node), 'draft');
check(!$project(['search_exclude' => TRUE] + $node), 'excluded');
$id = SearchPages::stamp($page);
$pages = [$id => $page];
check($id !== SearchPages::stamp($project(['teaser' => 'Revised'] + $node)), 'edit invalidates old ID');

$view = new FacetedSearch($fields, ['es_year' => '2025', 'es_section' => 'books', 'es_q' => '"[LINK:x]<b>']);
$query = $view->query([$id]);
check($query['query']['bool']['filter'][0]['ids']['values'] === [$id], 'gate before aggregations');
check(count($query['post_filter']['bool']['filter']) === 2, 'both filters affect hits');
check($query['aggs']['year']['filter']['bool']['filter'] === [['term' => ['facets.section' => 'books']]], 'exclude own filter');
$bad = new FacetedSearch($fields, ['es_year' => ['x'], 'es_q' => [], 'es_page' => '-1', 'es_unknown' => 'x']);
check(!isset($bad->query([$id])['post_filter']) && $bad->query([$id])['from'] === 0, 'reject invalid input');
check($bad->facet('unknown') === '', 'unknown facet');
$second = new FacetedSearch($fields, ['es_page' => '2']);
check($second->query([$id])['from'] === 10, 'pagination offset');

$fake = new SearchIndex('example.test', 'en', static fn() => [
  'hits' => ['total' => ['value' => 1], 'hits' => [['_id' => $id], ['_id' => 'stale', '_source' => ['title' => 'Secret']]]],
  'aggregations' => ['year' => ['options' => ['buckets' => [['key' => '2024', 'doc_count' => 2]]]]],
]);
$view->run($fake, $pages);
$html = $view->results();
check(str_contains($html, 'North &amp; South') && !str_contains($html, 'Secret'), 'render current data');
check(!str_contains($html, '[LINK') && !str_contains($html, '<b>') && str_contains($html, '&quot;'), 'escape HTML and Qtags');
check(str_contains($view->facet('year'), '2024 (2)') && str_contains($view->facet('year'), 'es_section=books'), 'retain other selections');
$view->run($fake, []);
check(str_contains($view->results(), 'No results.') && str_contains($view->facet('year'), '2025 (0)'), 'empty snapshot');

$log = [];
$fail = TRUE;
$writer = new SearchIndex('example.test', 'en', static function ($method, $path, $body = NULL) use (&$log, &$fail) {
  $log[] = [$method, $path, $body];
  if ($method === 'GET') {
    return [basename($path) . '-' . str_repeat('a', 20) => []];
  }
  if (str_ends_with($path, '/_bulk')) {
    check(str_ends_with($body, "\n") && substr_count($body, "\n") === 2, 'NDJSON framing');
    return ['errors' => $fail, 'items' => [[]]];
  }
  return ['acknowledged' => TRUE, '_shards' => ['failed' => 0]];
});
try {
  $writer->replace($pages, $fields);
  throw new \LogicException('Bulk failure was ignored');
}
catch (\RuntimeException $error) {
  check($error->getMessage() === 'Incomplete bulk indexing.', 'item failure');
}
check(count($log) === 4 && $log[3] === ['DELETE', $log[1][1], NULL], 'failed rebuild only removes staging');
$log = [];
$fail = FALSE;
$writer->replace($pages, $fields);
check($log[4][1] === '/_aliases' && count($log[4][2]['actions']) === 2, 'single swap after refresh');
check($log[5][0] === 'DELETE' && $log[5][1] !== $log[1][1], 'retire previous generation');
echo "Offline search checks passed.\n";

// Optional. Use a disposable local instance only, never a production cluster.
if (($argv[1] ?? '') === '--local') {
  check(getenv('QUANTA_ES_URL') === 'http://127.0.0.1:9200', 'local instance required');
  $index = SearchIndex::connect('quanta-search-test.invalid', 'en');
  $other = $project(['title' => 'North wind', 'timestamp' => 1704067200] + $node);
  $other['name'] = 'wind';
  $both = $pages + [SearchPages::stamp($other) => $other];
  $index->replace($both, $fields);
  $live = new FacetedSearch($fields, ['es_q' => 'North', 'es_year' => '2025']);
  $live->run($index, $both);
  check(str_contains($live->results(), 'North &amp; South') && !str_contains($live->results(), 'North wind'), 'live filter');
  check(str_contains($live->facet('year'), '2024 (1)'), 'live alternative');
  $live->run($index, $pages);
  check(!str_contains($live->facet('year'), '2024'), 'revoked page cannot contribute a bucket');
  $index->replace([], $fields);
  $live->run($index, $both);
  check(str_contains($live->results(), 'No results.'), 'empty rebuild');
  echo "Local Elasticsearch checks passed.\n";
}
