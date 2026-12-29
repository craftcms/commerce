<?php

declare(strict_types=1);

use CraftCms\Cms\Gql\ArgumentManager;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\Gql\Handlers\ForCustomer;

use function Pest\Laravel\actingAs;

function forCustomerArgument(mixed $value, bool $publicSchema): mixed
{
    app(Gql::class)->setActiveSchema(new GqlSchema(['isPublic' => $publicSchema]));

    $argumentManager = new ArgumentManager();
    $argumentManager->setHandler('forCustomer', new ForCustomer());

    return $argumentManager->prepareArguments(['forCustomer' => $value])['forCustomer'];
}

test('the public schema only returns another customer’s prices to order managers', function() {
    $customer = new User(['username' => 'gqlCustomer', 'email' => 'gqlCustomer@crafttest.com', 'active' => true]);
    Elements::saveElement($customer);

    // Guests get guest prices, on the public schema only
    expect(forCustomerArgument($customer->id, publicSchema: true))->toBeNull()
        ->and(forCustomerArgument($customer->id, publicSchema: false))->toBe($customer->id)
        ->and(forCustomerArgument(false, publicSchema: true))->toBeFalse();

    actingAs($customer, 'craft');
    expect(forCustomerArgument($customer->id, publicSchema: true))->toBe($customer->id);

    actingAs(User::find()->admin(true)->one(), 'craft');
    expect(forCustomerArgument($customer->id, publicSchema: true))->toBe($customer->id);
});
