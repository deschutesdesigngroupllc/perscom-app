<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EvolutionCatalog;

use App\Http\Controllers\Api\AuthorizesRequests;
use App\Http\Requests\Api\EvolutionCatalogRequest;
use App\Models\EvolutionCatalog;
use Orion\Http\Controllers\Controller;

class EvolutionCatalogController extends Controller
{
    use AuthorizesRequests;

    protected $model = EvolutionCatalog::class;

    protected $request = EvolutionCatalogRequest::class;

    /**
     * @return array<int, string>
     */
    public function includes(): array
    {
        return ['competencies', 'credentials', 'credentials.*'];
    }

    /**
     * @return array<int, string>
     */
    public function sortableBy(): array
    {
        return $this->columns();
    }

    /**
     * @return array<int, string>
     */
    public function searchableBy(): array
    {
        return $this->columns();
    }

    /**
     * @return array<int, string>
     */
    public function filterableBy(): array
    {
        return $this->columns();
    }

    /**
     * @return array<int, string>
     */
    protected function columns(): array
    {
        return [
            'id',
            'name',
            'description',
            'objective',
            'default_duration_minutes',
            'record_type',
            'record_text',
            'order',
            'created_at',
            'updated_at',
        ];
    }
}
