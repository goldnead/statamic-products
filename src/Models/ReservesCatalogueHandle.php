<?php

namespace Goldnead\StatamicProducts\Models;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

trait ReservesCatalogueHandle
{
    /** The shared primary key arbitrates concurrent saves across both tables. */
    public function save(array $options = [])
    {
        [$field, $owner] = $this instanceof Product ? ['handle', 'product_id'] : ['sku', 'variant_id'];
        if (! $this->isDirty($field)) {
            return parent::save($options);
        }

        $connection = $this->getConnection();

        return $connection->transaction(function () use ($connection, $options, $field, $owner) {
            if (! parent::save($options)) {
                return false;
            }

            try {
                $connection->table('product_catalogue_handles')->updateOrInsert(
                    [$owner => $this->getKey()], ['handle' => $this->getAttribute($field)]
                );
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages([$field => __('statamic-products::messages.sku_taken')]);
            }

            return true;
        });
    }
}
