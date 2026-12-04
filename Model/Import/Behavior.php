<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\ImportExport\Model\Import as ImportModel;
use Magento\ImportExport\Model\Source\Import\AbstractBehavior;

/**
 * The import behaviours offered for Redirect Rules, with a note under each in the import form.
 *
 * Core's "Basic" behaviours have the same three choices but no note for this entity; an admin who
 * can't read the source needs to know what Replace deletes before choosing it. The full definition
 * is in docs/import-export.md and on Planner.
 */
class Behavior extends AbstractBehavior
{
    /**
     * The behaviours the import form offers, by code.
     *
     * @return array<string, \Magento\Framework\Phrase>
     */
    public function toArray()
    {
        return [
            ImportModel::BEHAVIOR_APPEND  => __('Add/Update'),
            ImportModel::BEHAVIOR_REPLACE => __('Replace'),
            ImportModel::BEHAVIOR_DELETE  => __('Delete'),
        ];
    }

    /**
     * @inheritdoc
     */
    public function getCode()
    {
        return Columns::ENTITY_CODE;
    }

    /**
     * The note shown under each behaviour, for this entity only.
     *
     * @param string $entityCode
     * @return array<string, \Magento\Framework\Phrase>
     */
    public function getNotes($entityCode)
    {
        if ($entityCode !== Columns::ENTITY_CODE) {
            return [];
        }

        return [
            ImportModel::BEHAVIOR_APPEND => __(
                'A row updates the rule with the same request path, source and stores, or creates a new'
                . ' one. Other rules are left alone. A row that clashes with a different rule is refused.'
            ),
            ImportModel::BEHAVIOR_REPLACE => __(
                'As Add/Update, and then every rule the file does not list is deleted, for each source (manual or'
                . ' automatic) that the file contains. Export first if you want a copy of what is there now.'
            ),
            ImportModel::BEHAVIOR_DELETE => __(
                'Each row deletes the rule with the same request path, source and stores. Only those three'
                . ' columns are read. A row that matches no rule is refused.'
            ),
        ];
    }
}
