<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Relations\Pivot;

#[Table(name: 'evolution_catalog_competencies')]
class EvolutionCatalogCompetency extends Pivot {}
