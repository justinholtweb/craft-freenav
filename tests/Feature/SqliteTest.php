<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\FreeNav\Elements\Node;
use JustinHoltWeb\FreeNav\Enums\NodeType;
use JustinHoltWeb\FreeNav\Services\Renderer;
use JustinHoltWeb\FreeNav\Variables\FreeNavVariable;

/*
 * The install migration, node queries and structure handling on SQLite (issue #4).
 */

it('installs its tables on SQLite', function () {
    expect(DB::connection()->getDriverName())->toBe('sqlite')
        ->and(Schema::hasTable('freenav_menus'))->toBeTrue()
        ->and(Schema::hasTable('freenav_menu_sites'))->toBeTrue()
        ->and(Schema::hasColumns('freenav_nodes', ['craftIcon', 'generator', 'visibilityRules']))->toBeTrue();
});

it('saves, nests, queries and renders nodes', function () {
    $menu = $this->menu();
    $about = $this->node($menu, 'About', ['nodeType' => NodeType::Custom->value, 'customUrl' => 'https://example.com/about']);
    $this->node($menu, 'Team', ['nodeType' => NodeType::Custom->value, 'customUrl' => '/team'], $about);
    $this->node($menu, 'Contact');

    $nodes = Node::find()->menuHandle('main')->all();

    expect(array_map(fn (Node $n) => $n->title.':'.$n->level, $nodes))->toBe(['About:1', 'Team:2', 'Contact:1'])
        ->and(Node::find()->menuHandle('main')->level(1)->count())->toBe(2)
        ->and(Node::find()->menuHandle('main')->title('About')->one()?->getChildren()->all())->toHaveCount(1);

    $html = (string) app(Renderer::class)->render('main', ['cache' => false]);

    expect($html)->toContain('href="https://example.com/about"')
        ->toContain('href="/team"')
        ->toContain('Contact');
});

it('leaves out the children of a disabled node instead of hanging them on the sibling before it', function () {
    $menu = $this->menu();
    $this->node($menu, 'A');
    $b = $this->node($menu, 'B', ['enabled' => false]);
    $this->node($menu, 'B1', [], $b);
    $this->node($menu, 'C');

    $tree = app(FreeNavVariable::class)->tree('main');

    expect(array_map(fn (array $item) => [$item['node']->title, count($item['children'])], $tree))->toBe([['A', 0], ['C', 0]])
        ->and((string) app(Renderer::class)->render('main', ['cache' => false]))->not->toContain('B1');
});
