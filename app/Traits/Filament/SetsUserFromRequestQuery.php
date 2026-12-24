<?php

declare(strict_types=1);

namespace App\Traits\Filament;

use App\Filament\Forms\Components\MemberSelect;
use Filament\Resources\Pages\CreateRecord;

/**
 * @mixin CreateRecord
 */
trait SetsUserFromRequestQuery
{
    public function mountSetsUserFromRequestQuery(): void
    {
        $ids = MemberSelect::numericIdsFromQuery('user_id');

        if ($ids === []) {
            return;
        }

        data_set($this, $this->form->getStatePath().'.user_id', $ids);
    }
}
