<?php

declare(strict_types=1);

use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Product\Elements\Product;
use CraftCms\Commerce\Product\Variant\Actions\SetDefaultVariant;
use CraftCms\Commerce\Product\Variant\Elements\Variant;
use CraftCms\Commerce\Tests\Support\VariantQueryFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

use function Pest\Laravel\actingAs;

test('setting the default variant requires permission to save the product', function(bool $canSave) {
    $fixture = VariantQueryFixture::seed();
    $defaultVariantId = (int)DB::table(Table::PRODUCTS)->where('id', $fixture->tee->id)->value('defaultVariantId');
    $otherVariant = $defaultVariantId === $fixture->whiteVariant->id ? $fixture->blueVariant : $fixture->whiteVariant;

    actingAs(User::find()->admin(true)->one());
    if (!$canSave) {
        Gate::before(fn($user, string $ability, array $arguments) => $ability === 'save' && ($arguments[0] ?? null) instanceof Product ? false : null);
    }

    $action = new SetDefaultVariant();

    expect($action->performAction(Variant::find()->id($otherVariant->id)))->toBe($canSave)
        ->and((int)DB::table(Table::PRODUCTS)->where('id', $fixture->tee->id)->value('defaultVariantId'))
        ->toBe($canSave ? $otherVariant->id : $defaultVariantId);
})->with([
    'can save' => [true],
    'can’t save' => [false],
]);
