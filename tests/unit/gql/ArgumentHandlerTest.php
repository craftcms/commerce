<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\gql;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\gql\handlers\ForCustomer;
use craft\commerce\gql\handlers\HasProduct;
use craft\commerce\gql\handlers\HasVariant;
use craft\gql\ArgumentManager;
use craft\gql\handlers\RelatedEntries;
use craft\elements\User;
use craft\models\GqlSchema;
use UnitTester;

/**
 * ArgumentHandlerTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.6.5
 */
class ArgumentHandlerTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * Tests that HasProduct processes nested GQL relation arguments (e.g. relatedToEntries)
     * by delegating to ArgumentManager, converting them to proper relatedTo criteria.
     */
    public function testHasProductProcessesNestedRelationArgs(): void
    {
        $relatedEntryIds = [42, 99];

        $relatedEntriesHandler = $this->make(RelatedEntries::class, [
            'getIds' => fn() => [$relatedEntryIds],
        ]);

        $argumentManager = new ArgumentManager();
        $relatedEntriesHandler->setArgumentManager($argumentManager);
        $argumentManager->setHandler('relatedToEntries', $relatedEntriesHandler);

        $hasProductHandler = new HasProduct();
        $hasProductHandler->setArgumentManager($argumentManager);
        $argumentManager->setHandler('hasProduct', $hasProductHandler);

        $result = $argumentManager->prepareArguments([
            'hasProduct' => [
                'relatedToEntries' => [['section' => 'news']],
            ],
        ]);

        self::assertIsArray($result['hasProduct']);
        self::assertArrayNotHasKey('relatedToEntries', $result['hasProduct']);
        self::assertArrayHasKey('relatedTo', $result['hasProduct']);
        self::assertSame(['and', ['element' => $relatedEntryIds]], $result['hasProduct']['relatedTo']);
    }

    /**
     * Tests that HasProduct passes standard (non-GQL) criteria through unchanged.
     */
    public function testHasProductPassesThroughStandardArgs(): void
    {
        $argumentManager = new ArgumentManager();
        $hasProductHandler = new HasProduct();
        $hasProductHandler->setArgumentManager($argumentManager);
        $argumentManager->setHandler('hasProduct', $hasProductHandler);

        $result = $argumentManager->prepareArguments([
            'hasProduct' => [
                'slug' => 'rad-hoodie',
                'type' => 'hoodies',
            ],
        ]);

        self::assertSame(['slug' => 'rad-hoodie', 'type' => 'hoodies'], $result['hasProduct']);
    }

    /**
     * Tests that HasVariant processes nested GQL relation arguments (e.g. relatedToEntries)
     * by delegating to ArgumentManager, converting them to proper relatedTo criteria.
     */
    public function testHasVariantProcessesNestedRelationArgs(): void
    {
        $relatedEntryIds = [7, 13];

        $relatedEntriesHandler = $this->make(RelatedEntries::class, [
            'getIds' => fn() => [$relatedEntryIds],
        ]);

        $argumentManager = new ArgumentManager();
        $relatedEntriesHandler->setArgumentManager($argumentManager);
        $argumentManager->setHandler('relatedToEntries', $relatedEntriesHandler);

        $hasVariantHandler = new HasVariant();
        $hasVariantHandler->setArgumentManager($argumentManager);
        $argumentManager->setHandler('hasVariant', $hasVariantHandler);

        $result = $argumentManager->prepareArguments([
            'hasVariant' => [
                'relatedToEntries' => [['section' => 'news']],
            ],
        ]);

        self::assertIsArray($result['hasVariant']);
        self::assertArrayNotHasKey('relatedToEntries', $result['hasVariant']);
        self::assertArrayHasKey('relatedTo', $result['hasVariant']);
        self::assertSame(['and', ['element' => $relatedEntryIds]], $result['hasVariant']['relatedTo']);
    }

    /**
     * Tests that HasVariant passes standard (non-GQL) criteria through unchanged.
     */
    public function testHasVariantPassesThroughStandardArgs(): void
    {
        $argumentManager = new ArgumentManager();
        $hasVariantHandler = new HasVariant();
        $hasVariantHandler->setArgumentManager($argumentManager);
        $argumentManager->setHandler('hasVariant', $hasVariantHandler);

        $result = $argumentManager->prepareArguments([
            'hasVariant' => [
                'sku' => 'hct-blue',
            ],
        ]);

        self::assertSame(['sku' => 'hct-blue'], $result['hasVariant']);
    }

    /**
     * The public schema can't ask for another customer's prices, at the top level or in nested variant criteria.
     *
     * @param bool $isPublic
     * @param int|null $currentUserId
     * @param bool $canManageOrders
     * @param int|false|null $expected
     * @dataProvider forCustomerDataProvider
     */
    public function testForCustomer(bool $isPublic, ?int $currentUserId, bool $canManageOrders, int|false|null $expected): void
    {
        $argumentManager = new ArgumentManager();
        foreach (['forCustomer' => new ForCustomer(), 'hasVariant' => new HasVariant(), 'hasProduct' => new HasProduct()] as $name => $handler) {
            $handler->setArgumentManager($argumentManager);
            $argumentManager->setHandler($name, $handler);
        }

        $gql = Craft::$app->getGql();
        $originalIdentity = Craft::$app->getUser()->getIdentity();
        $gql->setActiveSchema(new GqlSchema(['isPublic' => $isPublic]));
        Craft::$app->getUser()->setIdentity($currentUserId ? $this->make(User::class, [
            'id' => $currentUserId,
            'can' => fn(string $permission) => $canManageOrders && $permission === 'commerce-manageOrders',
        ]) : null);

        try {
            $result = $argumentManager->prepareArguments([
                'forCustomer' => 999999,
                'hasVariant' => ['forCustomer' => 999999, 'price' => '< 10'],
                'hasProduct' => ['hasVariant' => ['forCustomer' => 999999]],
            ]);

            self::assertSame($expected, $result['forCustomer']);
            self::assertSame($expected, $result['hasVariant']['forCustomer']);
            self::assertSame($expected, $result['hasProduct']['hasVariant']['forCustomer']);
        } finally {
            $gql->setActiveSchema(null);
            Craft::$app->getUser()->setIdentity($originalIdentity);
        }
    }

    /**
     * @return array[]
     */
    public function forCustomerDataProvider(): array
    {
        return [
            'public-guest' => [true, null, false, null],
            'public-other-user' => [true, 5, false, null],
            'public-same-user' => [true, 999999, false, 999999],
            'public-order-manager' => [true, 5, true, 999999],
            'token-schema-guest' => [false, null, false, 999999],
        ];
    }
}
