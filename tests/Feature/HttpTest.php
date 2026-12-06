<?php

declare(strict_types=1);

use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\FreeNav\Elements\Node;
use JustinHoltWeb\FreeNav\Gql\Interfaces\NodeInterface;

use function CraftCms\Cms\cp_url;

/*
 * Generated children through the REST API and GraphQL, and the editor's Generated Children field.
 */

beforeEach(function () {
    $this->products = $this->section('products');
    $tools = $this->entry($this->products, 'Tools');
    $this->entry($this->products, 'Saws', $tools);
    $this->menu = $this->menu();
    $this->shop = $this->node($this->menu, 'Shop', ['generator' => ['source' => 'section:'.$this->products->uid]]);
});

it('includes generated children in the REST API', function () {
    $response = $this->getJson('/actions/free-nav/api/get-menu?handle=main')->assertOk();
    $shop = $response->json('nodes.0');

    expect($shop['title'])->toBe('Shop')
        ->and($shop['children'][0]['title'])->toBe('Tools')
        ->and($shop['children'][0]['generated'])->toBeTrue()
        ->and($shop['children'][0]['id'])->toBeNull()
        ->and($shop['children'][0]['children'][0]['title'])->toBe('Saws');
});

it('resolves generated children in GraphQL', function () {
    $resolve = NodeInterface::getFieldDefinitions()['children']['resolve'];
    $children = $resolve(Node::find()->id($this->shop->id)->one(), []);

    expect(array_map(fn (Node $node) => [$node->title, $node->isGenerated], $children))->toBe([['Tools', true]])
        ->and(array_map(fn (Node $node) => $node->title, $resolve($children[0], [])))->toBe(['Saws']);
});

it('shows the Generated Children field in the element editor', function () {
    $this->actingAs(User::find()->admin()->one());

    $refresh = $this->postJson(cp_url('actions/elements/update-field-layout'), ['elementId' => $this->shop->id, 'siteId' => $this->shop->siteId])->assertOk();
    $text = json_encode($refresh->json('ui')) ?: '';

    expect($text)->toContain('Generated Children', 'section:'.$this->products->uid, 'Under Entry');
});
