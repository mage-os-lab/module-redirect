<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Json\Helper\Data as JsonHelper;
use Magento\Framework\Phrase;
use Magento\ImportExport\Helper\Data as DataHelper;
use Magento\ImportExport\Model\Import as ImportModel;
use Magento\ImportExport\Model\Import\Entity\AbstractEntity;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\ImportExport\Model\ResourceModel\Helper as ResourceHelper;
use Magento\ImportExport\Model\ResourceModel\Import\Data as ImportData;

/**
 * The "Redirect Rules" import entity (System > Import, entity `mageos_redirect`).
 *
 * A non-EAV entity, built as core's Inventory `stock_sources` is: it extends core's entity base but
 * does not call its constructor, which would look the entity code up as an EAV entity type and
 * throw.
 *
 * **The file is validated whole, then written whole.** Core validates row by row and lets an admin
 * import the valid rows, skipping the rest. Rules are a set (one rule per path, source and store
 * view), so a partial import leaves a set nobody wrote. So:
 * - every row is read (RowParser) and the file is planned as a whole (Planner: duplicates within the
 *   file, conflicts with stored rules, what Replace and Delete would remove) before anything is
 *   saved for the import step;
 * - with any problem the file is refused with its row numbers, no data is staged, and core's
 *   validation strategy is overridden to "stop on error" with no allowed errors, whatever the admin
 *   chose, so the form offers no Import button;
 * - the import step reads the staged rows, plans again against the rules as they are now, and writes
 *   through RuleWriter inside one change event.
 *
 * Row numbers in messages are core's: 1 is the first row under the header.
 *
 * **Permissions.** Core checks only `Magento_ImportExport::import`. In an admin session the import
 * also needs `MageOS_Redirect::redirect_save`, and `::redirect_delete` for Replace and Delete (which
 * remove rules), checked in both validateData() and _importData(): the second is the step a forged
 * "start import" request would reach without the first. A refused role gets one clear error and
 * nothing is staged or written. Outside an admin session (the CLI, a queue consumer) there is no
 * admin role to check and nothing is checked: whoever runs those already has the server.
 */
class Redirect extends AbstractEntity
{
    /**
     * Rows read by validateRow() during the current validation, by the row's position in the file.
     *
     * @var Row[]
     */
    private array $rows = [];

    /**
     * Whether each row of the current validation was read without problems, by position.
     *
     * @var bool[]
     */
    private array $verdicts = [];

    /**
     * Neither parent constructor is called, as in Inventory's Sources: see the class comment.
     *
     * @param JsonHelper $jsonHelper
     * @param ProcessingErrorAggregatorInterface $errorAggregator
     * @param ResourceHelper $resourceHelper
     * @param DataHelper $dataHelper
     * @param ImportData $importData
     * @param RowParser $rowParser
     * @param Planner $planner
     * @param RuleWriter $ruleWriter
     * @param AuthorizationInterface $authorization
     * @param RoleLocatorInterface $roleLocator
     * @param CategoryPaths $categoryPaths Forgotten at the start of each run: see validateData() and _importData()
     */
    public function __construct(
        JsonHelper $jsonHelper,
        ProcessingErrorAggregatorInterface $errorAggregator,
        ResourceHelper $resourceHelper,
        DataHelper $dataHelper,
        ImportData $importData,
        private readonly RowParser $rowParser,
        private readonly Planner $planner,
        private readonly RuleWriter $ruleWriter,
        private readonly AuthorizationInterface $authorization,
        private readonly RoleLocatorInterface $roleLocator,
        private readonly CategoryPaths $categoryPaths
    ) {
        $this->jsonHelper       = $jsonHelper;
        $this->errorAggregator  = $errorAggregator;
        $this->_resourceHelper  = $resourceHelper;
        $this->_importExportData = $dataHelper;
        $this->_dataSourceModel = $importData;
        $this->needColumnCheck  = true;
        $this->validColumnNames = Columns::ALL;
        $this->logInHistory     = true;

        foreach ($this->errorMessageTemplates as $errorCode => $message) {
            $this->errorAggregator->addErrorMessageTemplate($errorCode, $message);
        }
    }

    /**
     * @inheritdoc
     */
    public function getEntityTypeCode()
    {
        return Columns::ENTITY_CODE;
    }

    /**
     * Check the header for the columns this behaviour needs, then the rows.
     *
     * Delete reads only the three columns that identify a rule; the others need the target as well.
     *
     * A check starts with a fresh read of the category tree (`category:` name paths are resolved
     * against it), so a worker that has already run a job never resolves a path against a tree from
     * before a category was renamed or moved. Every row of the check passes after this point.
     *
     * @throws LocalizedException The admin's role may not import redirects (core reports it as the
     *                            file's error, and nothing is staged)
     * @return ProcessingErrorAggregatorInterface
     */
    public function validateData()
    {
        $this->assertPermitted();
        if (!$this->_dataValidated) {
            $this->categoryPaths->_resetState();
            $this->rows      = [];
            $this->verdicts  = [];
            $this->_permanentAttributes = $this->getBehavior() === ImportModel::BEHAVIOR_DELETE
                ? [Columns::REQUEST_PATH, Columns::STORE_VIEW_CODE]
                : [Columns::REQUEST_PATH, Columns::TARGET, Columns::STORE_VIEW_CODE];
        }

        return parent::validateData();
    }

    /**
     * Read one row, remembering the verdict so core's second pass over the same row costs nothing.
     *
     * @param mixed[] $rowData
     * @param int $rowNum
     * @return bool
     */
    public function validateRow(array $rowData, $rowNum)
    {
        $rowNum = (int) $rowNum;
        if (isset($this->verdicts[$rowNum])) {
            return $this->verdicts[$rowNum];
        }

        $row = $this->rowParser->parse($rowNum, $rowData, $this->getBehavior());
        foreach ($row->errors as $error) {
            $this->addRowErrorText($rowNum, (string) $error);
        }
        if ($row->isValid()) {
            $this->rows[$rowNum] = $row;
        }

        return $this->verdicts[$rowNum] = $row->isValid();
    }

    /**
     * Read and plan the whole file first; stage rows for the import only when nothing is wrong.
     *
     * Core stages the valid rows as it validates. Here that happens only for a file without a
     * problem, so a refused file leaves nothing a forged "start import" request could write.
     *
     * @return $this
     */
    protected function _saveValidatedBunches()
    {
        $source = $this->_getSource();
        $source->rewind();
        $read = 0;
        while ($source->valid()) {
            $read++;
            try {
                $rowData = $source->current();
            } catch (\InvalidArgumentException $e) {
                $this->addRowErrorText((int) $source->key(), $e->getMessage());
                $source->next();
                continue;
            }
            $this->validateRow($rowData, $source->key());
            $source->next();
        }

        $plan = $this->planner->plan($this->getBehavior(), $this->rows);
        foreach ($plan->errors as $rowNum => $errors) {
            foreach ($errors as $error) {
                // The aggregator takes the row's position (Row::$key) and adds the one that is
                // shown as the row number itself; Row::number() is for text typed here (see _importData()).
                $this->addRowErrorText((int) $this->rows[(int) $rowNum]->key, (string) $error);
            }
        }

        if ($this->getErrorAggregator()->getErrorsCount() > 0) {
            $this->_processedRowsCount = $read;
            $this->getErrorAggregator()->initValidationStrategy(
                ProcessingErrorAggregatorInterface::VALIDATION_STRATEGY_STOP_ON_ERROR,
                0
            );

            return $this;
        }

        return parent::_saveValidatedBunches();
    }

    /**
     * Write the staged file.
     *
     * The rows are read and planned again here: this step may run in another request, minutes after
     * the check, against rules that have changed since. A plan with problems writes nothing.
     *
     * @throws LocalizedException The file no longer passes the check, or a write failed
     * @return bool
     */
    protected function _importData()
    {
        $this->assertPermitted();
        // The write step reads the rows again, perhaps in another process, minutes after the check:
        // it starts from a fresh read of the category tree too.
        $this->categoryPaths->_resetState();
        try {
            return $this->writeStagedRows();
        } finally {
            // A long-lived consumer must not keep the whole category tree in memory between jobs.
            $this->categoryPaths->_resetState();
        }
    }

    /**
     * Read the staged rows again, plan them and write the plan (the body of _importData()).
     *
     * @throws LocalizedException The file no longer passes the check, or a write failed
     * @return bool
     */
    private function writeStagedRows(): bool
    {
        $behavior = $this->getBehavior();
        $rows     = [];
        $problems = [];
        while ($bunch = $this->_dataSourceModel->getNextUniqueBunch($this->getIds())) {
            foreach ($bunch as $rowNum => $cells) {
                $row = $this->rowParser->parse((int) $rowNum, (array) $cells, $behavior);
                if ($row->isValid()) {
                    $rows[(int) $rowNum] = $row;
                    continue;
                }
                foreach ($row->errors as $error) {
                    $problems[] = __('Row %1: %2', $row->number(), (string) $error)->render();
                }
            }
        }

        $plan = $this->planner->plan($behavior, $rows);
        foreach ($plan->errors as $rowNum => $errors) {
            foreach ($errors as $error) {
                $problems[] = __('Row %1: %2', $rows[(int) $rowNum]->number(), (string) $error)->render();
            }
        }
        if ($problems !== []) {
            throw new LocalizedException(__(
                'Nothing was imported. The file no longer passes the check, most likely because rules changed'
                . ' after it was checked. Check the file again. First problems: %1',
                implode(' ', \array_slice($problems, 0, 5))
            ));
        }

        $counts = $this->ruleWriter->write($plan);
        $this->countItemsCreated += $counts['created'];
        $this->countItemsUpdated += $counts['updated'];
        $this->countItemsDeleted += $counts['deleted'];

        return true;
    }

    /**
     * Refuse an admin whose role may not do what this import does.
     *
     * @throws LocalizedException
     * @return void
     */
    private function assertPermitted(): void
    {
        $refusal = $this->refusal();
        if ($refusal !== null) {
            throw new LocalizedException($refusal);
        }
    }

    /**
     * Why the current admin may not run this import; null when allowed or when there is no admin.
     *
     * No admin role means the import runs outside an admin session (the CLI, a queue consumer),
     * where there is no role to check; see the class comment.
     *
     * @return Phrase|null
     */
    private function refusal(): ?Phrase
    {
        if ((string) $this->roleLocator->getAclRoleId() === '') {
            return null;
        }
        if (!$this->authorization->isAllowed('MageOS_Redirect::redirect_save')) {
            return __(
                'Your role may not import redirects. It needs "Save Redirects" under Marketing > SEO > Redirects'
                . ' in the role\'s resources. Nothing was imported.'
            );
        }
        $removes = \in_array(
            $this->getBehavior(),
            [ImportModel::BEHAVIOR_REPLACE, ImportModel::BEHAVIOR_DELETE],
            true
        );
        if ($removes && !$this->authorization->isAllowed('MageOS_Redirect::redirect_delete')) {
            return __(
                'Your role may not use Replace or Delete here, because they delete redirects. It needs'
                . ' "Delete Redirects" under Marketing > SEO > Redirects in the role\'s resources.'
                . ' Nothing was imported.'
            );
        }

        return null;
    }

    /**
     * Add a problem to the report, grouped under its own text.
     *
     * The text doubles as the error code: the aggregator ignores a second error with the same code on
     * the same row, and every distinct problem of a row must be kept. No column name is passed, since
     * the aggregator would run the text through sprintf().
     *
     * @param int $rowNum
     * @param string $message
     * @return void
     */
    private function addRowErrorText(int $rowNum, string $message): void
    {
        $this->addRowError($message, $rowNum, null, $message);
    }
}
