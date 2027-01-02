<?php
namespace Quanta\Common;

/**
 * Public, explicitly published pages only. Never render templates during cron.
 * Rebuild the same projection on read to invalidate stale index entries.
 */
final class SearchPages {
  const LIMIT = 2000;

  public static function fields(): array {
    $fields = ['section', 'year'];
    foreach (explode(',', (string) getenv('QUANTA_ES_FACETS')) as $extra) {
      $key = trim($extra);
      if (preg_match('/^search_[a-z][a-z0-9_]{0,39}$/D', $key)) {
        $fields[] = $key;
      }
    }
    return array_slice(array_unique($fields), 0, 10);
  }

  private static function plain($raw, int $limit): string {
    if (!is_string($raw)) {
      return '';
    }
    $value = preg_replace('/\[[^\]]*\]|<[^>]*>/', ' ', $raw);
    $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = trim(preg_replace('/\s+/u', ' ', $value));
    return self::truncate($value, $limit);
  }

  public static function truncate(string $text, int $limit): string {
    // Keep complete code points without requiring mbstring.
    return preg_match('/^.{0,' . $limit . '}/us', $text, $matches) ? $matches[0] : '';
  }

  public static function project(array $node, string $name, string $section, array $fields): ?array {
    $roles = $node['permissions']['node_view'] ?? [];
    if (($node['status'] ?? '') !== 'node-status-published'
      || !in_array('anonymous', (array) $roles, TRUE)
      || !empty($node['search_exclude'])) {
      return NULL;
    }
    $title = self::plain($node['title'] ?? '', 240);
    if ($title === '') {
      return NULL;
    }

    $facets = ['section' => [$section]];
    if (is_numeric($node['timestamp'] ?? NULL)) {
      $facets['year'] = [gmdate('Y', (int) $node['timestamp'])];
    }
    foreach (array_diff($fields, ['year', 'section']) as $field) {
      foreach (array_slice((array) ($node[$field] ?? []), 0, 20) as $value) {
        $item = self::plain($value, 80);
        if ($item !== '' && !in_array($item, $facets[$field] ?? [], TRUE)) {
          $facets[$field][] = $item;
        }
      }
    }

    return [
      'name' => $name,
      'title' => $title,
      'teaser' => self::plain($node['teaser'] ?? '', 512),
      'facets' => $facets,
    ];
  }

  public static function stamp(array $page): string {
    return hash('sha256', json_encode($page, JSON_THROW_ON_ERROR));
  }

  public static function snapshot(Environment $env, string $language, array $fields): array {
    $root = $env->dir['docroot'] . '/pages';
    if (!is_dir($root) || is_link($root) || !is_readable($root)) {
      throw new \RuntimeException('Missing or unreadable pages directory.');
    }
    $todo = [[$root, NULL]];
    $pages = [];
    $visited = 0;
    while ($todo) {
      [$parent, $section] = array_pop($todo);
      $children = $env->scanDirectory($parent, ['type' => Environment::DIR_DIRS, 'symlinks' => 'no']);
      foreach ($children as $name) {
        if (!preg_match('/^[\pL\pN][\pL\pN_.-]*$/uD', $name)) {
          continue;
        }
        if (++$visited > self::LIMIT) {
          throw new \RuntimeException('Search page limit exceeded.');
        }
        $path = $parent . '/' . $name;
        if (!is_readable($path)) {
          throw new \RuntimeException('Unreadable page directory.');
        }
        $group = $section ?? $name;
        $todo[] = [$path, $group];
        $data = $env->db()->load($name, ['at' => $path, 'lang' => $language, 'as' => 'array']);
        $page = self::project($data['json'] ?? [], $name, $group, $fields);
        if ($page !== NULL) {
          $pages[self::stamp($page)] = $page;
        }
      }
    }
    return $pages;
  }
}
