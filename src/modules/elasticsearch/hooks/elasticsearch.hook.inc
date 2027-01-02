<?php
namespace Quanta\Common;

/** Run from the site owner's crontab. No web endpoint performs writes. */
function elasticsearch_doctor_search_index(Environment $env, array $vars) {
  if (PHP_SAPI !== 'cli') {
    throw new \RuntimeException('Run search-index via CLI.');
  }
  $lock = fopen($env->dir['tmp'] . '/search-index.lock', 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    throw new \RuntimeException('Cannot obtain the site search lock.');
  }
  try {
    $languages = Localization::getEnabledLanguages($env);
    if (!$languages) {
      throw new \RuntimeException('No site languages configured.');
    }
    $fields = SearchPages::fields();
    foreach ($languages as $language) {
      $pages = SearchPages::snapshot($env, $language, $fields);
      SearchIndex::connect($env->host, $language)->replace($pages, $fields);
      $vars['doctor']->ok('Indexed ' . count($pages) . ' public pages for ' . $language);
    }
  }
  finally {
    fclose($lock);
  }
}
