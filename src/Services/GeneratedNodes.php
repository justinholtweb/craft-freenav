<?php

declare(strict_types=1);

namespace JustinHoltWeb\FreeNav\Services;

use CraftCms\Cms\Element\Data\EagerLoadPlan;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Sections;
use JustinHoltWeb\FreeNav\Elements\Node;
use JustinHoltWeb\FreeNav\Enums\NodeType;

use function CraftCms\Cms\t;

/**
 * Children a node lists from a section rather than storing: every live entry of the section, or
 * the descendants of one entry in a Structure section, down to a depth and with a limit per
 * parent. They're built when a menu is read and never saved, so they follow the section as
 * entries are added, moved, disabled or deleted.
 *
 * Generated children are unsaved `Node`s (`isGenerated`, no ID) of type Entry, linked to their
 * entry. The nodes they hang off get them as eager-loaded `children`, so `getChildren()`,
 * `isActive()`, `{% nav %}` and the presets treat them like any other node.
 *
 * A generator is stored on its node as `{source: "section:<uid>", entry: <uid>|null,
 * depth: int|null, limit: int|null, position: "after"|"before"}`: UIDs, so it carries across
 * environments and in export files.
 */
class GeneratedNodes
{
    public const string POSITION_AFTER = 'after';

    public const string POSITION_BEFORE = 'before';

    /** Sanity cap on how many nodes one generator adds, whatever its settings. */
    private const int MAX_NODES = 500;

    /**
     * The nodes, in structure order, with every generator's children added after (or before) the
     * generator's own children. Nodes deeper than `$maxLevel` are left out.
     *
     * @param  Node[]  $nodes
     * @return list<Node>
     */
    public function expand(array $nodes, ?int $maxLevel = null): array
    {
        $nodes = array_values($nodes);

        if (! array_filter($nodes, fn (Node $node) => $node->getGeneratorConfig() !== null)) {
            return $nodes;
        }

        $i = 0;

        return $this->flatten($this->withGenerated($this->nest($nodes, $i, (int) ($nodes[0]->level ?? 1)), $maxLevel));
    }

    /**
     * A node's children as a visitor sees them: its stored, enabled children with its generated
     * ones. What GraphQL and the REST API use, where a node's children are asked for one at a time.
     *
     * @return list<Node>
     */
    public function childrenOf(Node $node): array
    {
        $eager = $node->getEagerLoadedElements('children');

        if ($eager !== null || $node->isGenerated) {
            return array_values(array_filter($eager?->all() ?? [], fn ($child) => $child instanceof Node));
        }

        /** @var list<Node> $children */
        $children = Node::find()->descendantOf($node)->descendantDist(1)->siteId($node->siteId)->status('enabled')->all();

        if ($node->getGeneratorConfig() === null) {
            return $children;
        }

        $items = $this->withGenerated([['node' => $node, 'children' => array_map(fn (Node $child) => ['node' => $child, 'children' => null], $children)]], null);

        return array_map(fn (array $item) => $item['node'], $items[0]['children'] ?? []);
    }

    /**
     * What a generator lists, in words, for the control panel. Null when the node has none.
     */
    public static function describe(Node $node): ?string
    {
        $config = $node->getGeneratorConfig();

        if ($config === null) {
            return null;
        }

        $section = self::section($config);

        if ($section === null) {
            return t('Lists entries from a section that no longer exists', category: 'free-nav');
        }

        $entry = $config['entry'] !== null ? Entry::find()->uid($config['entry'])->status(null)->site('*')->unique()->one() : null;

        return $entry !== null
            ? t('Lists the entries under “{entry}” in {section}', ['entry' => (string) $entry->title, 'section' => (string) $section->name], category: 'free-nav')
            : t('Lists the entries of {section}', ['section' => (string) $section->name], category: 'free-nav');
    }

    /**
     * A stored or imported generator, cleaned up, or null when it has no source.
     *
     * @return array{source: string, entry: ?string, depth: ?int, limit: ?int, position: string}|null
     */
    public static function normalizeConfig(mixed $config): ?array
    {
        if (! is_array($config) || ! is_string($config['source'] ?? null) || trim($config['source']) === '') {
            return null;
        }

        $int = fn (mixed $value) => is_numeric($value) && (int) $value > 0 ? (int) $value : null;

        return [
            'source' => trim($config['source']),
            'entry' => is_string($config['entry'] ?? null) && $config['entry'] !== '' ? $config['entry'] : null,
            'depth' => $int($config['depth'] ?? null),
            'limit' => $int($config['limit'] ?? null),
            'position' => ($config['position'] ?? null) === self::POSITION_BEFORE ? self::POSITION_BEFORE : self::POSITION_AFTER,
        ];
    }

    /**
     * The node editor's posted settings as a stored generator. The entry picker posts IDs; they're
     * stored as UIDs.
     *
     * @param  array<mixed>  $posted
     * @return array{source: string, entry: ?string, depth: ?int, limit: ?int, position: string}|null
     */
    public static function configFromRequest(array $posted): ?array
    {
        $entry = $posted['entry'] ?? null;
        $entryId = is_array($entry) ? reset($entry) : $entry;

        if (is_numeric($entryId)) {
            $posted['entry'] = Entry::find()->id((int) $entryId)->status(null)->site('*')->unique()->one()?->uid;
        } elseif (! is_string($entry)) {
            $posted['entry'] = null;
        }

        return self::normalizeConfig($posted);
    }

    /**
     * Why a generator can't be used, or null when it can (or the node has none).
     *
     * @param  array<mixed>|string|null  $stored
     */
    public static function configError(array|string|null $stored): ?string
    {
        $decoded = is_string($stored) ? json_decode($stored, true) : $stored;

        if ($decoded === null || $decoded === [] || (is_array($decoded) && ($decoded['source'] ?? '') === '')) {
            return null;
        }

        $config = self::normalizeConfig($decoded);

        if ($config === null) {
            return t('Choose a section for the generated children.', category: 'free-nav');
        }

        $section = self::section($config);

        if ($section === null || $section->type === SectionType::Single) {
            return t('Generated children need a Channel or Structure section.', category: 'free-nav');
        }

        if ($config['entry'] !== null) {
            if ($section->type !== SectionType::Structure) {
                return t('Generated children can only start from an entry in a Structure section.', category: 'free-nav');
            }

            $entry = Entry::find()->uid($config['entry'])->status(null)->site('*')->unique()->one();

            if ($entry === null || $entry->sectionId !== $section->id) {
                return t('The entry to list the children of must be in {section}.', ['section' => (string) $section->name], category: 'free-nav');
            }
        }

        return null;
    }

    /**
     * The sections a generator can list, as `section:<uid>` options.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function sourceOptions(): array
    {
        $options = [];

        foreach (Sections::getAllSections() as $section) {
            if ($section->type !== SectionType::Single) {
                $options[] = ['label' => (string) $section->name, 'value' => 'section:'.$section->uid];
            }
        }

        return $options;
    }

    /**
     * @param  array{source: string, entry: ?string, depth: ?int, limit: ?int, position: string}  $config
     */
    private static function section(array $config): ?Section
    {
        if (! str_starts_with($config['source'], 'section:')) {
            return null;
        }

        return Sections::getSectionByUid(substr($config['source'], 8));
    }

    /**
     * Nests structure-ordered nodes by level.
     *
     * @param  list<Node>  $nodes
     * @return list<array{node: Node, children: list<array<string, mixed>>|null}>
     */
    private function nest(array $nodes, int &$i, int $level): array
    {
        $items = [];

        while ($i < count($nodes)) {
            $node = $nodes[$i];
            $nodeLevel = (int) ($node->level ?? 1);

            if ($nodeLevel < $level) {
                break;
            }

            $i++;
            $items[] = ['node' => $node, 'children' => $this->nest($nodes, $i, $nodeLevel + 1)];
        }

        return $items;
    }

    /**
     * Adds each generator's children to the nested items, and gives every node whose children
     * changed its children (and descendants) as eager-loaded elements.
     *
     * `children` is null for a stored node whose stored children weren't loaded with it; such a
     * node keeps answering `getChildren()` from the database unless it has a generator.
     *
     * @param  list<array{node: Node, children: list<array<string, mixed>>|null}>  $items
     * @return list<array{node: Node, children: list<array<string, mixed>>|null}>
     */
    private function withGenerated(array $items, ?int $maxLevel): array
    {
        foreach ($items as &$item) {
            /** @var Node $node */
            $node = $item['node'];
            $children = $item['children'] !== null ? $this->withGenerated($item['children'], $maxLevel) : null;
            $config = $node->getGeneratorConfig();

            if ($config !== null) {
                $generated = $this->generate($node, $config, $maxLevel);
                $children = $config['position'] === self::POSITION_BEFORE
                    ? [...$generated, ...($children ?? [])]
                    : [...($children ?? []), ...$generated];
                $this->setChildren($node, $children);
            }

            $item['children'] = $children;
        }

        return $items;
    }

    /**
     * @param  array{source: string, entry: ?string, depth: ?int, limit: ?int, position: string}  $config
     * @return list<array{node: Node, children: list<array<string, mixed>>}>
     */
    private function generate(Node $parent, array $config, ?int $maxLevel): array
    {
        $section = self::section($config);
        $baseLevel = (int) ($parent->level ?? 1);

        if ($section === null || $section->type === SectionType::Single || ($maxLevel !== null && $baseLevel >= $maxLevel)) {
            return [];
        }

        $query = Entry::find()->sectionId($section->id)->siteId($parent->siteId);
        $rootLevel = 0;

        if ($section->type === SectionType::Structure) {
            if ($config['entry'] !== null) {
                $root = Entry::find()->uid($config['entry'])->sectionId($section->id)->siteId($parent->siteId)->status(null)->one();

                if ($root === null) {
                    return [];
                }

                $query->descendantOf($root)->descendantDist($config['depth']);
                $rootLevel = (int) $root->level;
            } elseif ($config['depth'] !== null) {
                $query->level('<= '.$config['depth']);
            }
        }

        $flat = $section->type !== SectionType::Structure;

        // Every status, in structure order, so an entry that isn't live can be left out with its
        // descendants (a status filter would leave them looking like children of the entry
        // before it). A channel only needs its live entries.
        $entries = $flat
            ? $query->limit($config['limit'] !== null ? min($config['limit'], self::MAX_NODES) : self::MAX_NODES)->all()
            : $query->status(null)->limit(self::MAX_NODES)->all();

        // Structure order, so a level stack finds each entry's parent.
        $roots = [];
        $stack = []; // [entry level, &children, count]
        $skipBelow = null;

        foreach ($entries as $entry) {
            $level = $flat ? 1 : (int) $entry->level - $rootLevel;

            if ($skipBelow !== null && $level > $skipBelow) {
                continue;
            }

            $skipBelow = null;

            if ($entry->getStatus() !== Entry::STATUS_LIVE) {
                $skipBelow = $level;

                continue;
            }

            while ($stack !== [] && $stack[count($stack) - 1]['level'] >= $level) {
                array_pop($stack);
            }

            $parentLevel = $stack !== [] ? $stack[count($stack) - 1]['level'] : 0;

            if ($level > $parentLevel + 1 || ($maxLevel !== null && $baseLevel + $level > $maxLevel)) {
                $skipBelow = $level;

                continue;
            }

            $siblings = $stack !== [] ? count($stack[count($stack) - 1]['children']) : count($roots);

            if ($config['limit'] !== null && $siblings >= $config['limit']) {
                $skipBelow = $level;

                continue;
            }

            $item = ['node' => $this->nodeFor($parent, $entry, $baseLevel + $level), 'children' => []];

            if ($stack === []) {
                $roots[] = $item;
                $stack[] = ['level' => $level, 'children' => &$roots[array_key_last($roots)]['children']];
            } else {
                $top = &$stack[count($stack) - 1]['children'];
                $top[] = $item;
                $stack[] = ['level' => $level, 'children' => &$top[array_key_last($top)]['children']];
                unset($top);
            }
        }

        unset($stack);
        $this->setRelations($parent, $roots);

        return $roots;
    }

    private function nodeFor(Node $parent, Entry $entry, int $level): Node
    {
        $node = new Node;
        $node->isGenerated = true;
        $node->menuId = $parent->menuId;
        $node->siteId = $parent->siteId;
        $node->structureId = $parent->structureId;
        $node->title = (string) $entry->title;
        $node->nodeType = NodeType::Entry->value;
        $node->linkedElementId = $entry->id;
        $node->setLinkedElement($entry);
        $node->level = $level;
        $node->enabled = true;

        return $node;
    }

    /**
     * Gives each generated node its parent and children, all the way down.
     *
     * @param  list<array{node: Node, children: list<array<string, mixed>>}>  $items
     */
    private function setRelations(Node $parent, array $items): void
    {
        foreach ($items as $item) {
            $item['node']->setEagerLoadedElements('parent', [$parent], new EagerLoadPlan(handle: 'parent', alias: 'parent'));
            $this->setChildren($item['node'], $item['children']);
            $this->setRelations($item['node'], $item['children']);
        }
    }

    /**
     * @param  list<array<string, mixed>>|null  $children
     */
    private function setChildren(Node $node, ?array $children): void
    {
        $children ??= [];
        $node->setEagerLoadedElements('children', array_map(fn (array $item) => $item['node'], $children), new EagerLoadPlan(handle: 'children', alias: 'children'));
        $node->setEagerLoadedElements('descendants', $this->flatten($children), new EagerLoadPlan(handle: 'descendants', alias: 'descendants'));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<Node>
     */
    private function flatten(array $items): array
    {
        $nodes = [];

        foreach ($items as $item) {
            $nodes[] = $item['node'];

            if (! empty($item['children'])) {
                array_push($nodes, ...$this->flatten($item['children']));
            }
        }

        return $nodes;
    }
}
