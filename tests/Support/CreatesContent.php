<?php

declare(strict_types=1);

namespace JustinHoltWeb\FreeNav\Tests\Support;

use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use JustinHoltWeb\FreeNav\Elements\Node;
use JustinHoltWeb\FreeNav\Enums\NodeType;
use JustinHoltWeb\FreeNav\Models\Menu;
use JustinHoltWeb\FreeNav\Services\Menus;
use JustinHoltWeb\FreeNav\Services\Nodes;

/**
 * Menus, nodes and sections saved through FreeNav's and Craft's own services.
 */
trait CreatesContent
{
    private ?EntryType $pageType = null;

    protected function menu(string $handle = 'main', ?FieldLayout $layout = null): Menu
    {
        $menus = app(Menus::class);
        $menu = new Menu;
        $menu->name = ucfirst($handle);
        $menu->handle = $handle;
        $menu->setSiteSettings($menus->allSitesSettings());

        if ($layout !== null) {
            $menu->setFieldLayout($layout);
        }

        expect($menus->saveMenu($menu))->toBeTrue();

        return $menus->getMenuByHandle($handle) ?? $menu;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function node(Menu $menu, string $title, array $attributes = [], ?Node $parent = null): Node
    {
        $node = new Node;
        $node->menuId = $menu->id;
        $node->siteId = Sites::getPrimarySite()->id;
        $node->title = $title;
        $node->nodeType = NodeType::Passive->value;

        foreach ($attributes as $name => $value) {
            $node->$name = $value;
        }

        expect(Elements::saveElement($node))->toBeTrue(implode(' ', $node->getFirstErrors()));
        expect(app(Nodes::class)->placeNode($menu, $node, $parent))->toBeTrue();

        return $node;
    }

    protected function pageType(): EntryType
    {
        if ($this->pageType !== null) {
            return $this->pageType;
        }

        $type = new EntryType(['name' => 'Page', 'handle' => 'page']);
        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([['name' => 'Content', 'elements' => [new EntryTitleField]]]);
        $type->setFieldLayout($layout);
        expect(EntryTypes::saveEntryType($type))->toBeTrue();

        return $this->pageType = $type;
    }

    protected function section(string $handle, SectionType $type = SectionType::Structure): Section
    {
        $section = new Section([
            'name' => ucfirst($handle),
            'handle' => $handle,
            'type' => $type,
            'siteSettings' => [
                new SectionSiteSettings([
                    'siteId' => Sites::getPrimarySite()->id,
                    'enabledByDefault' => true,
                    'hasUrls' => true,
                    'uriFormat' => $handle.'/{slug}',
                    'template' => 'index',
                ]),
            ],
        ]);
        $section->setEntryTypes([$this->pageType()]);
        expect(Sections::saveSection($section))->toBeTrue();

        return $section;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function entry(Section $section, string $title, ?Entry $parent = null, array $attributes = []): Entry
    {
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $this->pageType()->id,
            'siteId' => Sites::getPrimarySite()->id,
            'title' => $title,
            ...$attributes,
        ]);

        if ($parent !== null) {
            $entry->setParentId($parent->id);
        }

        expect(Elements::saveElement($entry))->toBeTrue(implode(' ', $entry->getFirstErrors()));

        return $entry;
    }
}
