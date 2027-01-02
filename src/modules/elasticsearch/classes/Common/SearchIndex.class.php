<?php
namespace Quanta\Common;

/** One alias per host and language. Only the CLI hook calls replace(). */
final class SearchIndex {
  private string $alias;

  public function __construct(string $host, string $language, private \Closure $request) {
    $this->alias = 'quanta-pages-' . substr(hash('sha256', $host . "\0" . $language), 0, 24);
  }

  public static function connect(string $host, string $language): self {
    $url = rtrim((string) getenv('QUANTA_ES_URL'), '/');
    if (!preg_match('~^https://[a-z0-9.-]+(:[0-9]+)?$|^http://127\.0\.0\.1:[0-9]+$~iD', $url)) {
      throw new \RuntimeException('Set QUANTA_ES_URL to an HTTPS origin or loopback HTTP port.');
    }
    $username = getenv('QUANTA_ES_USER');
    $password = getenv('QUANTA_ES_PASSWORD');
    if (!$username || !$password || !function_exists('curl_init')) {
      throw new \RuntimeException('Search requires cURL and configured credentials.');
    }

    return new self($host, $language, static function ($method, $path, $body = NULL) use ($url, $username, $password) {
      $bulk = is_string($body);
      $handle = curl_init($url . $path);
      curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => TRUE,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => PHP_SAPI === 'cli' ? 45 : 4,
        CURLOPT_USERPWD => $username . ':' . $password,
        CURLOPT_HTTPHEADER => ['Content-Type: application/' . ($bulk ? 'x-ndjson' : 'json')],
      ]);
      if ($body !== NULL) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $bulk ? $body : json_encode($body, JSON_THROW_ON_ERROR));
      }
      $response = curl_exec($handle);
      $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
      if ($status === 404 && $method === 'GET' && str_starts_with($path, '/_alias/')) {
        return [];
      }
      if ($response === FALSE || $status < 200 || $status >= 300) {
        throw new \RuntimeException('Elasticsearch request failed (HTTP ' . $status . ').');
      }
      return json_decode($response, TRUE, 64, JSON_THROW_ON_ERROR);
    });
  }

  public function replace(array $pages, array $fields): void {
    $call = $this->request;
    $old = array_keys($call('GET', '/_alias/' . $this->alias));
    foreach ($old as $name) {
      if (!preg_match('/^' . $this->alias . '-[0-9a-f]{20}$/D', $name)) {
        throw new \RuntimeException('Unexpected index behind search alias.');
      }
    }

    $new = $this->alias . '-' . bin2hex(random_bytes(10));
    $mapping = [
      'name' => ['type' => 'keyword'],
      'title' => ['type' => 'text'],
      'teaser' => ['type' => 'text'],
      'facets' => ['properties' => array_fill_keys($fields, ['type' => 'keyword'])],
    ];
    $created = $call('PUT', '/' . $new, [
      'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
      'mappings' => ['dynamic' => 'strict', 'properties' => $mapping],
    ]);
    if (empty($created['acknowledged'])) {
      throw new \RuntimeException('Index creation was not acknowledged.');
    }

    try {
      foreach (array_chunk($pages, 100, TRUE) as $chunk) {
        $lines = '';
        foreach ($chunk as $id => $page) {
          $lines .= json_encode(['index' => ['_id' => $id]], JSON_THROW_ON_ERROR) . "\n";
          $lines .= json_encode($page, JSON_THROW_ON_ERROR) . "\n";
        }
        $result = $call('POST', '/' . $new . '/_bulk', $lines);
        if (($result['errors'] ?? TRUE) !== FALSE || count($result['items'] ?? []) !== count($chunk)) {
          throw new \RuntimeException('Incomplete bulk indexing.');
        }
      }
      $refresh = $call('POST', '/' . $new . '/_refresh');
      if (($refresh['_shards']['failed'] ?? -1) !== 0) {
        throw new \RuntimeException('Index refresh failed.');
      }
    }
    catch (\Throwable $failure) {
      // This index cannot yet be serving traffic.
      $call('DELETE', '/' . $new);
      throw $failure;
    }

    $actions = [];
    foreach ($old as $name) {
      $actions[] = ['remove' => ['index' => $name, 'alias' => $this->alias, 'must_exist' => TRUE]];
    }
    $actions[] = ['add' => ['index' => $new, 'alias' => $this->alias]];
    // A timeout here is ambiguous. Never delete the new generation on that path.
    $swap = $call('POST', '/_aliases', ['actions' => $actions]);
    if (empty($swap['acknowledged']) || !empty($swap['errors'])) {
      throw new \RuntimeException('Check search alias before retrying.');
    }
    foreach ($old as $name) {
      $call('DELETE', '/' . $name);
    }
  }

  public function search(array $query): array {
    $result = ($this->request)('POST', '/' . $this->alias . '/_search', $query);
    if (!empty($result['timed_out']) || !empty($result['_shards']['failed']) || !isset($result['hits']['hits'])) {
      throw new \RuntimeException('Incomplete search results.');
    }
    return $result;
  }
}
