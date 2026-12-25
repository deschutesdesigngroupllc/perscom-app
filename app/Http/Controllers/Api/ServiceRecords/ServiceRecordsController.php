<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceRecords;

use App\Http\Controllers\Api\AuthorizesRequests;
use App\Http\Requests\Api\ServiceRecordRequest;
use App\Models\ServiceRecord;
use Orion\Http\Controllers\Controller;

class ServiceRecordsController extends Controller
{
    use AuthorizesRequests;

    protected $model = ServiceRecord::class;

    protected $request = ServiceRecordRequest::class;

    /**
     * @return array<int, string>
     */
    public function includes(): array
    {
        return [
            'attachments',
            'author',
            'author.*',
            'comments',
            'comments.*',
            'document',
            'evolution',
            'evolution.*',
            'user',
            'user.*',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function sortableBy(): array
    {
        return [
            'id',
            'user_id',
            'user.*',
            'document_id',
            'document.*',
            'author_id',
            'author.*',
            'evolution_id',
            'text',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function searchableBy(): array
    {
        return [
            'id',
            'user_id',
            'document_id',
            'author_id',
            'evolution_id',
            'text',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function filterableBy(): array
    {
        return [
            'id',
            'user_id',
            'user.*',
            'document_id',
            'document.*',
            'author_id',
            'author.*',
            'evolution_id',
            'text',
            'created_at',
            'updated_at',
        ];
    }
}
