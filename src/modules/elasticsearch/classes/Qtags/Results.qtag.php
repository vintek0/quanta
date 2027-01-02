<?php
namespace Quanta\Qtags;

use Quanta\Common\FacetedSearch;

class Results extends Qtag {
  public function render() {
    return FacetedSearch::current($this->env)?->results() ?? '';
  }
}
