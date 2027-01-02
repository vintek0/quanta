<?php
namespace Quanta\Qtags;

use Quanta\Common\FacetedSearch;

class Facets extends Qtag {
  public function render() {
    return FacetedSearch::current($this->env)?->facet((string) $this->getTarget()) ?? '';
  }
}
