<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Ui\Message;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Redirect\Ui\Message\ErrorList;
use PHPUnit\Framework\TestCase;

/**
 * Each problem the Validator found is a message of its own, not Magento's generic aggregate text.
 */
class ErrorListTest extends TestCase
{
    public function testSeveralProblemsAreListedOneByOne(): void
    {
        $exception = new InputException();
        $exception->addError(__('First.'));
        $exception->addError(__('Second.'));

        $this->assertSame(['First.', 'Second.'], (new ErrorList())->of($exception));
    }

    public function testOneProblemIsItsOwnMessage(): void
    {
        $exception = new InputException();
        $exception->addError(__('Only.'));

        $this->assertSame(['Only.'], (new ErrorList())->of($exception));
    }

    public function testFieldCodesBecomeFormLabels(): void
    {
        $exception = new InputException();
        $exception->addError(__('"request_path" is required.'));
        $exception->addError(__('"store_ids" is required: list them.'));
        $exception->addError(__('"expires_at" 2020-01-01 is not in the future.'));
        $exception->addError(__('"target_entity_id" is required when "target_type" is cms_page.'));
        $exception->addError(__('"target_entity_id" is required when "target_type" is product.'));

        $this->assertSame(
            [
                '"Request Path" is required.',
                '"Store" is required: list them.',
                '"Expires" 2020-01-01 is not in the future.',
                '"CMS Page" is required when "Redirect To" is cms_page.',
                '"Product ID" is required when "Redirect To" is product.',
            ],
            (new ErrorList())->of($exception)
        );
    }

    public function testEveryFieldCodeHasItsOwnLabel(): void
    {
        $exception = new InputException();
        $codes = [
            'request_path', 'target_path', 'target_type', 'redirect_type', 'not_found_only', 'is_active',
            'store_ids', 'expires_at', 'comment', 'source', 'sort_order', 'target_entity_id',
        ];
        foreach ($codes as $code) {
            $exception->addError(__('"%1" is wrong.', $code));
        }

        $this->assertSame(
            [
                '"Request Path" is wrong.',
                '"Target URL or Path" is wrong.',
                '"Redirect To" is wrong.',
                '"Redirect Type" is wrong.',
                '"Only When Not Found" is wrong.',
                '"Active" is wrong.',
                '"Store" is wrong.',
                '"Expires" is wrong.',
                '"Comment" is wrong.',
                '"Source" is wrong.',
                '"Priority" is wrong.',
                '"Redirect To" is wrong.',
            ],
            (new ErrorList())->of($exception)
        );
    }

    public function testTheInstallationRootMessageIsAboutTheCategoryField(): void
    {
        $exception = new InputException();
        $exception->addError(__(
            '"target_entity_id" is 0, the installation root category, which applies only in stores whose root'
            . ' category is 0; every store this rule is limited to has a root category of its own.'
        ));

        $this->assertSame(
            ['"Category" is 0, the installation root category, which applies only in stores whose root category'
                . ' is 0; every store this rule is limited to has a root category of its own.'],
            (new ErrorList())->of($exception)
        );
    }

    public function testTheEntityIdIsLabelledByTheTargetTypeTheMessageNames(): void
    {
        $exception = new InputException();
        $exception->addError(__('"target_entity_id" is required when "target_type" is category.'));
        $exception->addError(__('"target_entity_id" is bad; "target_type" is url.'));
        $exception->addError(__('"target_entity_id" is productive, and this_is_product is not a type.'));

        $this->assertSame(
            [
                '"Category" is required when "Redirect To" is category.',
                '"Redirect To" is bad; "Redirect To" is url.',
                '"Redirect To" is productive, and this_is_product is not a type.',
            ],
            (new ErrorList())->of($exception)
        );
    }

    public function testAnAggregateWithoutDetailsGivesItsOwnMessage(): void
    {
        $this->assertSame(
            ['One or more input exceptions have occurred.'],
            (new ErrorList())->of(new InputException())
        );
    }

    public function testAQuotedValueThatIsNotAFieldCodeIsLeftAlone(): void
    {
        $this->assertSame(
            ['"Request Path" "comment-x" and a path /request_path stay.'],
            (new ErrorList())->of(
                new LocalizedException(__('"request_path" "comment-x" and a path /request_path stay.'))
            )
        );
    }

    public function testAnyOtherLocalizedExceptionIsItsMessage(): void
    {
        $this->assertSame(['Nope.'], (new ErrorList())->of(new LocalizedException(__('Nope.'))));
    }
}
