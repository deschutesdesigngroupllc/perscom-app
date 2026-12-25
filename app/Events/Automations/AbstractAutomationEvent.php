<?php

declare(strict_types=1);

namespace App\Events\Automations;

use App\Contracts\AutomationTriggerable;
use App\Data\Automations\AutomationContextData;
use App\Data\Automations\DeletedModelData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;

abstract class AbstractAutomationEvent implements AutomationTriggerable
{
    use Dispatchable;
    use SerializesModels {
        getSerializedPropertyValue as protected getSerializedModelIdentifier;
        getRestoredPropertyValue as protected getRestoredModelIdentifier;
    }

    protected ?Model $causer = null;

    /**
     * @param  array<string, array{old: mixed, new: mixed}>|null  $changedAttributes
     */
    public function __construct(
        protected Model $subject,
        protected ?array $changedAttributes = null,
    ) {
        $this->causer = Auth::user();
    }

    abstract public function getTriggerType(): string;

    /**
     * Build changed attributes array from model's dirty attributes.
     *
     * @return array<string, array{old: mixed, new: mixed}>|null
     */
    public static function buildChangedAttributes(Model $model): ?array
    {
        $changes = $model->getChanges();

        if (blank($changes)) {
            return null;
        }

        $result = [];
        foreach ($changes as $key => $newValue) {
            $result[$key] = [
                'old' => $model->getOriginal($key),
                'new' => $newValue,
            ];
        }

        return $result;
    }

    public function getSubject(): Model
    {
        return $this->subject;
    }

    public function getChangedAttributes(): ?array
    {
        return $this->changedAttributes;
    }

    public function getCauser(): ?Model
    {
        return $this->causer;
    }

    public function getExpressionContext(): AutomationContextData
    {
        return AutomationContextData::fromModel(
            subject: $this->subject,
            causer: $this->causer,
            changedAttributes: $this->changedAttributes,
        );
    }

    /**
     * Get the property value prepared for serialization.
     *
     * A deleted model is carried as its attributes, since its row cannot be fetched again.
     *
     * @param  mixed  $value
     * @param  bool  $withRelations
     * @return mixed
     */
    protected function getSerializedPropertyValue($value, $withRelations = true)
    {
        if ($value instanceof Model && ! $value->exists) {
            return DeletedModelData::fromModel($value);
        }

        return $this->getSerializedModelIdentifier($value, $withRelations);
    }

    /**
     * Get the restored property value after deserialization.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected function getRestoredPropertyValue($value)
    {
        if ($value instanceof DeletedModelData) {
            return $value->toModel();
        }

        return $this->getRestoredModelIdentifier($value);
    }
}
