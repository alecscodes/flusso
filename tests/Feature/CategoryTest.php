<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;

test('user can create a category', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->post(route('categories.store'), ['name' => 'Pets', 'type' => 'expense', 'icon' => 'dog', 'color' => '#7c3aed'])
        ->assertRedirect(route('categories.index'))
        ->assertInertiaFlash('toast.message', 'Category created.');

    expect($user->categories()->sole()->only(['name', 'icon', 'color']))->toBe(['name' => 'Pets', 'icon' => 'dog', 'color' => '#7c3aed']);
});

test('user can update a category', function () {
    $user = User::factory()->create();
    $category = Category::factory()->create(['user_id' => $user->id, 'name' => 'Pets', 'type' => 'expense', 'color' => '#7c3aed']);

    actingAs($user)
        ->put(route('categories.update', $category), ['name' => 'Animals', 'type' => 'expense', 'color' => null])
        ->assertRedirect(route('categories.index'))
        ->assertInertiaFlash('toast.message', 'Category updated.');

    expect($category->fresh()->only(['name', 'color']))->toBe(['name' => 'Animals', 'color' => null]);
});

test('category input is validated on create and update', function (array $overrides, string $field) {
    $user = User::factory()->create();
    $category = Category::factory()->create(['user_id' => $user->id, 'name' => 'Pets', 'type' => 'expense']);
    $input = ['name' => 'New', 'type' => 'expense', 'color' => '#7c3aed', ...$overrides];

    actingAs($user)->post(route('categories.store'), $input)->assertSessionHasErrors($field);
    actingAs($user)->put(route('categories.update', $category), $input)->assertSessionHasErrors($field);

    expect($user->categories()->pluck('name')->all())->toBe(['Pets']);
})->with([
    'no name' => [['name' => ''], 'name'],
    'a type that does not exist' => [['type' => 'transfer'], 'type'],
    'a color that is not hex' => [['color' => 'red;x:y'], 'color'],
]);

test('a deleted category is no longer offered but its transactions keep showing it', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);
    $category = Category::factory()->create(['user_id' => $user->id, 'name' => 'Pets', 'type' => 'expense']);
    Transaction::factory()->create(['user_id' => $user->id, 'account_id' => $account->id, 'category_id' => $category->id]);

    actingAs($user)->delete(route('categories.destroy', $category))
        ->assertRedirect(route('categories.index'))
        ->assertInertiaFlash('toast.message', 'Category deleted.');

    expect($category->fresh()->trashed())->toBeTrue();
    actingAs($user)->get(route('transactions.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('categories', 0)
        ->where('transactions.data.0.category.name', 'Pets'));
});

test('users cannot change or delete another users category', function () {
    $theirs = Category::factory()->create(['name' => 'Theirs', 'type' => 'expense']);
    $user = User::factory()->create();

    actingAs($user)->put(route('categories.update', $theirs), ['name' => 'Mine', 'type' => 'expense'])->assertForbidden();
    actingAs($user)->delete(route('categories.destroy', $theirs))->assertForbidden();

    expect($theirs->fresh()->name)->toBe('Theirs')
        ->and($theirs->fresh()->trashed())->toBeFalse();
});
