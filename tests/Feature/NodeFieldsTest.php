<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Conditions\HasDescendantsRule;
use CraftCms\Cms\Element\Conditions\LevelConditionRule;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\TitleField;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use JustinHoltWeb\FreeNav\Elements\Conditions\NodeCondition;
use JustinHoltWeb\FreeNav\Elements\Node;
use JustinHoltWeb\FreeNav\FieldLayoutElements\GeneratorField;
use JustinHoltWeb\FreeNav\Services\Menus;
use JustinHoltWeb\FreeNav\Services\MenuTransfer;
use JustinHoltWeb\FreeNav\Services\Renderer;

/*
 * Custom fields on nodes (issue #4): export and import, a field for one level only, and the mega
 * preset's description option.
 */

beforeEach(function () {
    $this->description = new PlainText(['name' => 'Description', 'handle' => 'navDescription']);
    expect(Fields::saveField($this->description))->toBeTrue();

    $this->related = new Entries(['name' => 'Featured', 'handle' => 'navFeatured']);
    expect(Fields::saveField($this->related))->toBeTrue();

    $layout = new FieldLayout(['type' => Node::class]);
    $layout->setTabs([['name' => 'Node', 'elements' => [new TitleField(['attribute' => 'title']), new CustomField($this->description), new CustomField($this->related), new GeneratorField]]]);

    $this->pages = $this->section('pages');
    $this->page = $this->entry($this->pages, 'Spring Sale');
    $this->menu = $this->menu('main', $layout);
});

function nodeWithFields(): Node
{
    $node = test()->node(test()->menu, 'Shop');
    $node->setFieldValue('navDescription', 'Everything for the garden');
    $node->setFieldValue('navFeatured', [test()->page->id]);
    expect(Elements::saveElement($node))->toBeTrue();

    return $node;
}

it('exports custom field values, relations by UID, and the node layout', function () {
    nodeWithFields();

    $export = app(MenuTransfer::class)->exportMenu($this->menu);

    expect($export['freeNav'])->toBe('1.4.0')
        ->and($export['nodes'][0]['fields'])->toBe(['navDescription' => 'Everything for the garden', 'navFeatured' => [$this->page->uid]])
        ->and(collect($export['menu']['fieldLayout']['tabs'][0]['elements'])->pluck('type')->all())->toContain(CustomField::class, GeneratorField::class);
});

it('imports them into a menu it creates, with the layout, and into an existing one', function () {
    nodeWithFields();
    $export = app(MenuTransfer::class)->exportMenu($this->menu);

    $result = app(MenuTransfer::class)->importMenu($export, 'copy');
    expect($result->getSuccess())->toBeTrue($result->errors[0] ?? '')
        ->and($result->warnings)->toBe([]);

    $copy = Node::find()->menuHandle('copy')->one();
    expect($copy?->getFieldValue('navDescription'))->toBe('Everything for the garden')
        ->and($copy?->getFieldValue('navFeatured')->ids())->toBe([$this->page->id]);

    $result = app(MenuTransfer::class)->importMenu($export, 'main', replace: true);
    expect($result->getSuccess())->toBeTrue()
        ->and(Node::find()->menuHandle('main')->one()?->getFieldValue('navDescription'))->toBe('Everything for the garden');
});

it('warns about fields the menu doesn’t have and related elements that don’t exist', function () {
    nodeWithFields();
    $export = app(MenuTransfer::class)->exportMenu($this->menu);
    $export['nodes'][0]['fields']['nope'] = 'x';
    $export['nodes'][0]['fields']['navFeatured'][] = 'no-such-uid';

    $result = app(MenuTransfer::class)->importMenu($export, 'main', replace: true);

    expect($result->getSuccess())->toBeTrue()
        ->and(implode("\n", $result->warnings))->toContain('“nope”', '1 of the items in “Featured”')
        ->and(Node::find()->menuHandle('main')->one()?->getFieldValue('navFeatured')->ids())->toBe([$this->page->id]);
});

it('only builds a layout from safe elements and fields that exist here', function () {
    $export = app(MenuTransfer::class)->exportMenu($this->menu);
    $export['menu']['fieldLayout']['tabs'][0]['elements'][] = ['type' => 'CraftCms\\Cms\\FieldLayout\\LayoutElements\\Template', 'template' => '_secret'];
    $export['menu']['fieldLayout']['tabs'][0]['elements'][] = ['type' => CustomField::class, 'fieldUid' => 'missing-field'];
    $export['menu']['fieldLayout']['generatedFields'] = [['name' => 'Evil', 'template' => '{{ craft.app }}']];

    $result = app(MenuTransfer::class)->importMenu($export, 'copy');
    $layout = app(Menus::class)->getMenuByHandle('copy')?->getFieldLayout();
    $types = collect($layout?->getTabs()[0]->getElements())->map(fn ($element) => $element::class)->all();

    expect($result->getSuccess())->toBeTrue()
        ->and($types)->not->toContain('CraftCms\\Cms\\FieldLayout\\LayoutElements\\Template')
        ->and($layout?->getGeneratedFields())->toBe([])
        ->and(implode("\n", $result->warnings))->toContain('doesn’t exist here');
});

it('copies custom field values when a menu is duplicated', function () {
    nodeWithFields();

    $copy = app(Menus::class)->duplicateMenu($this->menu);

    expect(Node::find()->menuId($copy?->id)->one()?->getFieldValue('navDescription'))->toBe('Everything for the garden');
});

it('offers Level and Has Descendants rules for the node layout', function () {
    $types = collect((new NodeCondition(Node::class))->getSelectableConditionRules())->map(fn ($rule) => $rule::class)->all();

    expect($types)->toContain(LevelConditionRule::class, HasDescendantsRule::class);

    $shop = $this->node($this->menu, 'Shop');
    $child = $this->node($this->menu, 'Child', [], $shop);
    $rule = new LevelConditionRule(['operator' => '=', 'value' => 1]);

    expect($rule->matchElement(Node::find()->id($shop->id)->one()))->toBeTrue()
        ->and($rule->matchElement(Node::find()->id($child->id)->one()))->toBeFalse();
});

it('shows a description field in the mega preset', function () {
    $shop = nodeWithFields();
    $this->node($this->menu, 'Garden', [], $shop);

    $html = (string) app(Renderer::class)->render('main', ['cache' => false, 'preset' => 'mega', 'descriptionField' => 'navDescription']);

    expect($html)->not->toContain('freenav-mega-description'); // level 1 is the bar

    $column = $this->node($this->menu, 'Column', [], Node::find()->id($shop->id)->one());
    $column->setFieldValue('navDescription', 'Tools & more');
    expect(Elements::saveElement($column))->toBeTrue();

    $html = (string) app(Renderer::class)->render('main', ['cache' => false, 'preset' => 'mega', 'descriptionField' => 'navDescription']);

    expect($html)->toContain('<span class="freenav-mega-description">Tools &amp; more</span>');
});
