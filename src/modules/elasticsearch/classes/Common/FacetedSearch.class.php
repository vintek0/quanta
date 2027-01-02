<?php
namespace Quanta\Common;

final class FacetedSearch {
  const SIZE = 10;
  private string $text;
  private int $page;
  private array $selected = [];
  private array $response = [];
  private array $pages = [];
  private string $prefix = '';
  private bool $failed = FALSE;

  public function __construct(private array $fields, array $input) {
    $this->text = self::parameter($input['es_q'] ?? '', 160);
    $number = $input['es_page'] ?? '';
    $this->page = is_string($number) && preg_match('/^[1-9][0-9]{0,2}$/D', $number)
      ? min((int) $number, (int) ceil(SearchPages::LIMIT / self::SIZE)) : 1;
    foreach ($fields as $field) {
      $value = self::parameter($input['es_' . $field] ?? '', 80);
      if ($value !== '') {
        $this->selected[$field] = $value;
      }
    }
  }

  private static function parameter($value, int $limit): string {
    return is_string($value) ? SearchPages::truncate(trim($value), $limit) : '';
  }

  public static function current(Environment $env): ?self {
    if (!getenv('QUANTA_ES_URL')) {
      return NULL;
    }
    $language = Localization::getLanguage($env);
    $key = 'quanta_public_search_' . $language;
    $cached = $env->getData($key);
    if ($cached instanceof self) {
      return $cached;
    }

    $search = new self(SearchPages::fields(), $_GET);
    try {
      if (!in_array($language, Localization::getEnabledLanguages($env), TRUE)) {
        throw new \RuntimeException('Unknown search language.');
      }
      if (Localization::getLanguageNegotiation($env) === Localization::LANGUAGE_NEGOTIATION_PREFIX) {
        $search->prefix = '/' . rawurlencode($language);
      }
      $pages = SearchPages::snapshot($env, $language, $search->fields);
      $search->run(SearchIndex::connect($env->host, $language), $pages);
    }
    catch (\Throwable $failure) {
      $search->failed = TRUE;
      error_log('Quanta public search unavailable (' . get_class($failure) . ').');
    }
    $env->setData($key, $search);
    return $search;
  }

  public function run(SearchIndex $index, array $pages): void {
    $this->pages = $pages;
    $this->response = $pages ? $index->search($this->query(array_keys($pages))) : [];
  }

  public function query(array $ids): array {
    // Restrict hits AND aggregations before computing buckets. Stale versions
    // no longer have a matching ID, even when their node name is unchanged.
    $bool = ['filter' => [['ids' => ['values' => $ids]]]];
    if ($this->text !== '') {
      $bool['must'] = [['multi_match' => ['query' => $this->text, 'fields' => ['title^3', 'teaser']]]];
    }
    $query = [
      'query' => ['bool' => $bool],
      'from' => ($this->page - 1) * self::SIZE,
      'size' => self::SIZE,
      'sort' => [['_score' => 'desc'], ['name' => 'asc']],
      '_source' => FALSE,
      'track_total_hits' => TRUE,
    ];
    $filters = [];
    foreach ($this->selected as $field => $value) {
      $filters[$field] = ['term' => ['facets.' . $field => $value]];
    }
    if ($filters) {
      $query['post_filter'] = ['bool' => ['filter' => array_values($filters)]];
    }
    foreach ($this->fields as $field) {
      // A selection narrows every other facet, leaving alternatives visible.
      $others = array_diff_key($filters, [$field => TRUE]);
      $query['aggs'][$field] = [
        'filter' => $others ? ['bool' => ['filter' => array_values($others)]] : ['match_all' => (object) []],
        'aggs' => ['options' => ['terms' => ['field' => 'facets.' . $field, 'size' => 30]]],
      ];
    }
    return $query;
  }

  private static function escape(string $value): string {
    // The result may go through another Qtag expansion pass.
    return strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
      ['[' => '&#91;', ']' => '&#93;', '{' => '&#123;', '}' => '&#125;']);
  }

  private function link(array $selected, int $page = 1): string {
    $params = ['es_q' => $this->text];
    foreach ($selected as $field => $value) {
      $params['es_' . $field] = $value;
    }
    if ($page > 1) {
      $params['es_page'] = $page;
    }
    return '?' . self::escape(http_build_query($params, '', '&', PHP_QUERY_RFC3986));
  }

  private function total(): int {
    return (int) ($this->response['hits']['total']['value'] ?? 0);
  }

  public function facet(string $field): string {
    if ($this->failed || !in_array($field, $this->fields, TRUE)) {
      return '';
    }
    $label = self::escape(ucfirst(str_replace('_', ' ', $field)));
    $active = $this->selected[$field] ?? NULL;
    $counts = [];
    foreach ($this->response['aggregations'][$field]['options']['buckets'] ?? [] as $bucket) {
      $counts[$bucket['key']] = (int) $bucket['doc_count'];
    }
    if ($active !== NULL) {
      $counts[$active] = $this->total();
    }
    if (!$counts) {
      return '';
    }
    $clear = array_diff_key($this->selected, [$field => TRUE]);
    $html = '<nav class="search-facet" aria-label="' . $label . '"><strong>' . $label . '</strong><ul>';
    $html .= '<li><a href="' . $this->link($clear) . '"' . ($active === NULL ? ' aria-current="true"' : '') . '>All</a></li>';
    foreach ($counts as $value => $count) {
      $current = (string) $value === $active ? ' aria-current="true"' : '';
      $html .= '<li><a href="' . $this->link([$field => $value] + $clear) . '"' . $current . '>'
        . self::escape((string) $value) . ' (' . $count . ')</a></li>';
    }
    return $html . '</ul></nav>';
  }

  public function results(): string {
    if ($this->failed) {
      return '<p role="status">Search is temporarily unavailable.</p>';
    }
    $html = '<form method="get" role="search"><label>Search <input type="search" maxlength="160" name="es_q" value="'
      . self::escape($this->text) . '"></label>';
    foreach ($this->selected as $field => $value) {
      $html .= '<input type="hidden" name="es_' . $field . '" value="' . self::escape($value) . '">';
    }
    $html .= '<button type="submit">Search</button> <a href="?es_q=">Reset</a></form>';
    $total = $this->total();
    if (!$total) {
      return $html . '<p role="status">No results.</p>';
    }
    if (($this->page - 1) * self::SIZE >= $total) {
      return $html . '<a href="' . $this->link($this->selected) . '">Return to first page</a>';
    }
    $html .= '<p role="status">Results: ' . $total . '</p><ul class="search-results">';
    foreach ($this->response['hits']['hits'] as $hit) {
      $page = $this->pages[$hit['_id']] ?? NULL;
      if ($page) {
        $html .= '<li><a href="' . $this->prefix . '/' . rawurlencode($page['name']) . '">'
          . self::escape($page['title']) . '</a><p>' . self::escape($page['teaser']) . '</p></li>';
      }
    }
    $html .= '</ul>';
    if ($this->page > 1) {
      $html .= '<a rel="prev" href="' . $this->link($this->selected, $this->page - 1) . '">Previous</a> ';
    }
    if ($this->page * self::SIZE < $total) {
      $html .= '<a rel="next" href="' . $this->link($this->selected, $this->page + 1) . '">Next</a>';
    }
    return $html;
  }
}
