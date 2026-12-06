<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Elements;
use JustinHoltWeb\FreeNav\Elements\Node;
use JustinHoltWeb\FreeNav\Enums\NodeType;
use JustinHoltWeb\FreeNav\Services\GeneratedNodes;
use JustinHoltWeb\FreeNav\Services\MenuCache;
use JustinHoltWeb\FreeNav\Services\MenuTransfer;
use JustinHoltWeb\FreeNav\Services\Renderer;
use JustinHoltWeb\FreeNav\Variables\FreeNavVariable;

/*
 * A node that lists a section's entries (issue #3).
 */

/**
 * @param  list<Node>  $nodes
 * @return list<string>
 */
function outline(array $nodes): array
{
    return array_map(fn (Node $node) => str_repeat('-', (int) $node->level - 1).$node->title.($node->isGenerated ? '*' : ''), $nodes);
}

beforeEach(function () {
    // Products > (Tools > Saws, Drills), Garden > Hoses, Paint
    $this->products = $this->section('products');
    $tools = $this->entry($this->products, 'Tools');
    $this->entry($this->products, 'Saws', $tools);
    $this->entry($this->products, 'Drills', $tools);
    $garden = $this->entry($this->products, 'Garden');
    $this->entry($this->products, 'Hoses', $garden);
    $this->entry($this->products, 'Paint');
    $this->tools = $tools;

    $this->menu = $this->menu();
});

function generator(array $config): array
{
    return ['source' => 'section:'.test()->products->uid, ...$config];
}

it('lists a structure section under a node, after its own children', function () {
    $shop = $this->node($this->menu, 'Shop', ['generator' => generator([])]);
    $this->node($this->menu, 'Sale', [], $shop);
    $this->node($this->menu, 'About');

    $nodes = app(GeneratedNodes::class)->expand(Node::find()->menuHandle('main')->all());

    expect(outline($nodes))->toBe([
        'Shop', '-Sale', '-Tools*', '--Saws*', '--Drills*', '-Garden*', '--Hoses*', '-Paint*', 'About',
    ]);

    $shop = $nodes[0];
    expect(outline($shop->getChildren()->all()))->toBe(['-Sale', '-Tools*', '-Garden*', '-Paint*'])
        ->and($nodes[2]->getNodeType())->toBe(NodeType::Entry)
        ->and($nodes[2]->getUrl())->toBe($this->tools->getUrl())
        ->and($nodes[2]->id)->toBeNull()
        ->and(outline($nodes[2]->getChildren()->all()))->toBe(['--Saws*', '--Drills*'])
        ->and($nodes[2]->getParent()?->title)->toBe('Shop');
});

it('goes before the node’s own children, to a depth, with a limit per parent', function () {
    $shop = $this->node($this->menu, 'Shop', ['generator' => generator(['position' => 'before', 'depth' => 1, 'limit' => 2])]);
    $this->node($this->menu, 'Sale', [], $shop);

    expect(outline(app(GeneratedNodes::class)->expand(Node::find()->menuHandle('main')->all())))
        ->toBe(['Shop', '-Tools*', '-Garden*', '-Sale']);
});

it('lists the descendants of one entry', function () {
    $this->node($this->menu, 'Tools', ['generator' => generator(['entry' => $this->tools->uid])]);

    expect(outline(app(GeneratedNodes::class)->expand(Node::find()->menuHandle('main')->all())))
        ->toBe(['Tools', '-Saws*', '-Drills*']);
});

it('lists a channel flat, newest first, up to the limit', function () {
    $news = $this->section('news', SectionType::Channel);
    $this->entry($news, 'Old', attributes: ['postDate' => new DateTime('-2 days')]);
    $this->entry($news, 'New', attributes: ['postDate' => new DateTime('-1 day')]);
    $this->entry($news, 'Oldest', attributes: ['postDate' => new DateTime('-3 days')]);
    $this->node($this->menu, 'News', ['generator' => ['source' => 'section:'.$news->uid, 'limit' => 2]]);

    expect(outline(app(GeneratedNodes::class)->expand(Node::find()->menuHandle('main')->all())))
        ->toBe(['News', '-New*', '-Old*']);
});

it('follows the section: disabled entries drop out with their descendants, new ones appear', function () {
    $this->node($this->menu, 'Shop', ['generator' => generator([])]);
    $this->tools->enabled = false;
    expect(Elements::saveElement($this->tools))->toBeTrue();
    $this->entry($this->products, 'Lighting');

    expect(outline(app(GeneratedNodes::class)->expand(Node::find()->menuHandle('main')->all())))
        ->toBe(['Shop', '-Garden*', '--Hoses*', '-Paint*', '-Lighting*']);
});

it('renders in every preset, respects maxLevel and the parent’s visibility rules', function () {
    $this->node($this->menu, 'Shop', ['generator' => generator([])]);
    $render = fn (array $options = []) => (string) app(Renderer::class)->render('main', ['cache' => false, ...$options]);

    foreach (['default', 'dropdown', 'sidebar', 'footer', 'mega'] as $preset) {
        expect($render(['preset' => $preset]))->toContain('Saws', 'Hoses')->toContain($this->tools->getUrl());
    }

    expect($render(['maxLevel' => 2]))->toContain('Tools')->not->toContain('Saws');

    $shop = Node::find()->menuHandle('main')->title('Shop')->one();
    $shop->visibilityRules = [['type' => 'loggedIn', 'operator' => 'is', 'value' => true]];
    expect(Elements::saveElement($shop))->toBeTrue();

    expect($render())->not->toContain('Tools');
});

it('reaches templates through tree() and nodes(), but not narrowed queries', function () {
    $this->node($this->menu, 'Shop', ['generator' => generator(['depth' => 1])]);
    $variable = app(FreeNavVariable::class);

    $tree = $variable->tree('main');
    expect(array_map(fn (array $item) => $item['node']->title, $tree[0]['children']))->toBe(['Tools', 'Garden', 'Paint'])
        ->and(outline($variable->nodes('main')->all()))->toBe(['Shop', '-Tools*', '-Garden*', '-Paint*'])
        ->and(outline($variable->nodes('main')->withGenerated(false)->all()))->toBe(['Shop'])
        ->and(outline($variable->nodes('main')->level(1)->all()))->toBe(['Shop']);
});

it('clears the cached menu when an entry is added to the section', function () {
    $this->node($this->menu, 'Shop', ['generator' => generator([])]);
    app(MenuCache::class)->invalidateAll();
    $render = fn () => (string) app(Renderer::class)->render('main', ['cache' => true]);

    expect($render())->not->toContain('Lighting');

    $this->entry($this->products, 'Lighting');

    expect($render())->toContain('Lighting');
});

it('is checked when saved, set from the editor’s fields, and carried by export files', function () {
    $node = new Node;
    $node->setAttributesFromRequest(['generator' => ['source' => 'section:'.$this->products->uid, 'entry' => [$this->tools->id], 'depth' => '2', 'limit' => '', 'position' => 'before']]);

    expect($node->getGeneratorConfig())->toBe([
        'source' => 'section:'.$this->products->uid, 'entry' => $this->tools->uid, 'depth' => 2, 'limit' => null, 'position' => 'before',
    ]);

    $other = $this->section('other');
    $stray = $this->entry($other, 'Stray');
    expect(GeneratedNodes::configError(['source' => 'section:'.$this->products->uid, 'entry' => $stray->uid]))->toContain('must be in')
        ->and(GeneratedNodes::configError(['source' => 'section:nope']))->toContain('Channel or Structure')
        ->and(GeneratedNodes::configError(['source' => '']))->toBeNull();

    $this->node($this->menu, 'Shop', ['generator' => generator(['depth' => 1])]);
    $export = app(MenuTransfer::class)->exportMenu($this->menu);

    expect($export['nodes'][0]['generator']['source'])->toBe('section:'.$this->products->uid)
        ->and($export['nodes'])->toHaveCount(1); // generated children aren't exported

    $result = app(MenuTransfer::class)->importMenu($export, 'copy');
    expect($result->getSuccess())->toBeTrue()
        ->and(Node::find()->menuHandle('copy')->one()?->getGeneratorConfig()['depth'])->toBe(1);
});

it('describes itself for the control panel', function () {
    $node = $this->node($this->menu, 'Tools', ['generator' => generator(['entry' => $this->tools->uid])]);

    expect(GeneratedNodes::describe($node))->toBe('Lists the entries under “Tools” in Products');
});

it('marks generated children as live entries, so they pass the dead-link check', function () {
    $this->node($this->menu, 'Shop', ['generator' => generator(['depth' => 1])]);
    $nodes = app(GeneratedNodes::class)->expand(Node::find()->menuHandle('main')->all());

    expect(array_filter($nodes, fn (Node $node) => ! $node->isVisible()))->toBe([])
        ->and($nodes[1]->getLinkedElement())->toBeInstanceOf(Entry::class);
});
