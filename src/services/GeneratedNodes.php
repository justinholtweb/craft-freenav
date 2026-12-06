<?php

namespace justinholt\freenav\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\Category;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\models\Section;
use justinholt\freenav\elements\Node;
use justinholt\freenav\enums\NodeType;
use yii\base\Component;

/**
 * Children a node lists rather than stores: the live entries of a section (or the descendants of
 * one entry in a Structure section), the categories of a group, or the products of a Commerce
 * product type, down to a depth and with a limit per parent. They're built when a menu is read
 * and never saved, so they follow their source as items are added, moved, disabled or deleted.
 *
 * Generated children are unsaved `Node`s (`isGenerated`, no ID) of the matching element type,
 * linked to their element. The nodes they hang off get them as eager-loaded `children`, so
 * `getChildren()`, `isActive()`, `{% nav %}` and the presets treat them like any other node.
 *
 * A generator is stored on its node as `{source: "section:<uid>"|"categoryGroup:<uid>"|
 * "productType:<uid>", entry: <uid>|null, depth: int|null, limit: int|null,
 * position: "after"|"before"}`: UIDs, so it carries across environments and in export files.
 */
class GeneratedNodes extends Component
{
    public const POSITION_AFTER = 'after';
    public const POSITION_BEFORE = 'before';

    /** Sanity cap on how many items one generator reads, whatever its settings. */
    private const MAX_NODES = 500;

    /**
     * The nodes, in structure order, with every generator's children added after (or before) the
     * generator's own children. Nodes deeper than `$maxLevel` are left out.
     *
     * @param Node[] $nodes
     * @return Node[]
     */
    public function expand(array $nodes, ?int $maxLevel = null): array
    {
        $nodes = array_values($nodes);

        if (!array_filter($nodes, fn(Node $node) => $node->getGeneratorConfig() !== null)) {
            return $nodes;
        }

        $i = 0;

        return $this->_flatten($this->_withGenerated($this->_nest($nodes, $i, (int)($nodes[0]->level ?? 1)), $maxLevel));
    }

    /**
     * A node's children as a visitor sees them: its stored, enabled children with its generated
     * ones. What GraphQL and the REST API use, where a node's children are asked for one at a time.
     *
     * @return Node[]
     */
    public function childrenOf(Node $node): array
    {
        $eager = $node->getEagerLoadedElements('children');

        if ($eager !== null || $node->isGenerated) {
            return array_values(array_filter($eager?->all() ?? [], fn($child) => $child instanceof Node));
        }

        /** @var Node[] $children */
        $children = Node::find()->descendantOf($node)->descendantDist(1)->siteId($node->siteId)->status('enabled')->all();

        if ($node->getGeneratorConfig() === null) {
            return $children;
        }

        $items = $this->_withGenerated([['node' => $node, 'children' => array_map(fn(Node $child) => ['node' => $child, 'children' => null], $children)]], null);

        return array_map(fn(array $item) => $item['node'], $items[0]['children'] ?? []);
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

        $source = self::_source($config);

        if ($source === null) {
            return Craft::t('free-nav', 'Lists items from a source that no longer exists');
        }

        $entry = $config['entry'] !== null ? Entry::find()->uid($config['entry'])->status(null)->site('*')->unique()->one() : null;

        return $entry !== null
            ? Craft::t('free-nav', 'Lists the entries under “{entry}” in {source}', ['entry' => $entry->title, 'source' => $source['name']])
            : Craft::t('free-nav', 'Lists {source}', ['source' => $source['name']]);
    }

    /**
     * A stored or imported generator, cleaned up, or null when it has no source.
     *
     * @return array{source: string, entry: ?string, depth: ?int, limit: ?int, position: string}|null
     */
    public static function normalizeConfig(mixed $config): ?array
    {
        if (!is_array($config) || !is_string($config['source'] ?? null) || trim($config['source']) === '') {
            return null;
        }

        $int = fn(mixed $value) => is_numeric($value) && (int)$value > 0 ? (int)$value : null;

        return [
            'source' => trim($config['source']),
            'entry' => is_string($config['entry'] ?? null) && $config['entry'] !== '' ? $config['entry'] : null,
            'depth' => $int($config['depth'] ?? null),
            'limit' => $int($config['limit'] ?? null),
            'position' => ($config['position'] ?? null) === self::POSITION_BEFORE ? self::POSITION_BEFORE : self::POSITION_AFTER,
        ];
    }

    /**
     * The edit panel's posted settings as a stored generator. The entry picker posts IDs; they're
     * stored as UIDs.
     */
    public static function configFromPost(array $posted): ?array
    {
        $entry = $posted['entry'] ?? null;
        $entryId = is_array($entry) ? reset($entry) : $entry;

        if (is_numeric($entryId)) {
            $posted['entry'] = Entry::find()->id((int)$entryId)->status(null)->site('*')->unique()->one()?->uid;
        } elseif (!is_string($entry)) {
            $posted['entry'] = null;
        }

        return self::normalizeConfig($posted);
    }

    /**
     * Why a generator can't be used, or null when it can (or the node has none).
     */
    public static function configError(array|string|null $stored): ?string
    {
        $decoded = is_string($stored) ? Json::decodeIfJson($stored) : $stored;

        if ($decoded === null || $decoded === [] || (is_array($decoded) && ($decoded['source'] ?? '') === '')) {
            return null;
        }

        $config = self::normalizeConfig($decoded);

        if ($config === null) {
            return Craft::t('free-nav', 'Choose a source for the generated children.');
        }

        $source = self::_source($config);

        if ($source === null) {
            return Craft::t('free-nav', 'Generated children need a Channel or Structure section, a category group or a product type.');
        }

        if ($config['entry'] !== null) {
            if ($source['type'] !== 'section' || !$source['structure']) {
                return Craft::t('free-nav', 'Generated children can only start from an entry in a Structure section.');
            }

            $entry = Entry::find()->uid($config['entry'])->status(null)->site('*')->unique()->one();

            if ($entry === null || $entry->sectionId !== $source['id']) {
                return Craft::t('free-nav', 'The entry to list the children of must be in {section}.', ['section' => $source['name']]);
            }
        }

        return null;
    }

    /**
     * What a generator can list, as `{label, value}` options grouped by kind.
     *
     * @return array<int, array>
     */
    public static function sourceOptions(): array
    {
        $options = [['label' => Craft::t('free-nav', 'None'), 'value' => '']];
        $sections = array_filter(Craft::$app->getEntries()->getAllSections(), fn(Section $section) => $section->type !== Section::TYPE_SINGLE);

        if ($sections) {
            $options[] = ['optgroup' => Craft::t('app', 'Sections')];
            foreach ($sections as $section) {
                $options[] = ['label' => $section->name, 'value' => 'section:' . $section->uid];
            }
        }

        if ($groups = Craft::$app->getCategories()->getAllGroups()) {
            $options[] = ['optgroup' => Craft::t('app', 'Category Groups')];
            foreach ($groups as $group) {
                $options[] = ['label' => $group->name, 'value' => 'categoryGroup:' . $group->uid];
            }
        }

        if (($commerce = self::_commerce()) && ($types = $commerce->getProductTypes()->getAllProductTypes())) {
            $options[] = ['optgroup' => Craft::t('free-nav', 'Product Types')];
            foreach ($types as $type) {
                $options[] = ['label' => $type->name, 'value' => 'productType:' . $type->uid];
            }
        }

        return $options;
    }

    /**
     * The source a generator names, or null when it doesn't exist (or can't be listed).
     *
     * @return array{type: string, id: int, name: string, structure: bool}|null
     */
    private static function _source(array $config): ?array
    {
        [$type, $uid] = array_pad(explode(':', $config['source'], 2), 2, '');

        switch ($type) {
            case 'section':
                $section = Craft::$app->getEntries()->getSectionByUid($uid);
                return $section && $section->type !== Section::TYPE_SINGLE
                    ? ['type' => 'section', 'id' => (int)$section->id, 'name' => $section->name, 'structure' => $section->type === Section::TYPE_STRUCTURE]
                    : null;
            case 'categoryGroup':
                $group = Craft::$app->getCategories()->getGroupByUid($uid);
                return $group ? ['type' => 'categoryGroup', 'id' => (int)$group->id, 'name' => $group->name, 'structure' => true] : null;
            case 'productType':
                $productType = self::_commerce()?->getProductTypes()->getProductTypeByUid($uid);
                return $productType ? ['type' => 'productType', 'id' => (int)$productType->id, 'name' => $productType->name, 'structure' => false] : null;
        }

        return null;
    }

    /**
     * Commerce's plugin instance when it's installed and enabled.
     */
    private static function _commerce(): ?object
    {
        $class = 'craft\\commerce\\Plugin';

        return class_exists($class) && Craft::$app->getPlugins()->isPluginEnabled('commerce') ? $class::getInstance() : null;
    }

    private function _nest(array $nodes, int &$i, int $level): array
    {
        $items = [];

        while ($i < count($nodes)) {
            $node = $nodes[$i];
            $nodeLevel = (int)($node->level ?? 1);

            if ($nodeLevel < $level) {
                break;
            }

            $i++;
            $items[] = ['node' => $node, 'children' => $this->_nest($nodes, $i, $nodeLevel + 1)];
        }

        return $items;
    }

    /**
     * Adds each generator's children to the nested items, and gives every node whose children
     * changed its children (and descendants) as eager-loaded elements. `children` is null for a
     * stored node whose stored children weren't loaded with it.
     */
    private function _withGenerated(array $items, ?int $maxLevel): array
    {
        foreach ($items as &$item) {
            /** @var Node $node */
            $node = $item['node'];
            $children = $item['children'] !== null ? $this->_withGenerated($item['children'], $maxLevel) : null;
            $config = $node->getGeneratorConfig();

            if ($config !== null) {
                $generated = $this->_generate($node, $config, $maxLevel);
                $children = $config['position'] === self::POSITION_BEFORE
                    ? array_merge($generated, $children ?? [])
                    : array_merge($children ?? [], $generated);
                $this->_setChildren($node, $children);
            }

            $item['children'] = $children;
        }

        return $items;
    }

    private function _generate(Node $parent, array $config, ?int $maxLevel): array
    {
        $source = self::_source($config);
        $baseLevel = (int)($parent->level ?? 1);

        if ($source === null || ($maxLevel !== null && $baseLevel >= $maxLevel)) {
            return [];
        }

        [$query, $nodeType] = match ($source['type']) {
            'section' => [Entry::find()->sectionId($source['id']), NodeType::Entry],
            'categoryGroup' => [Category::find()->groupId($source['id']), NodeType::Category],
            'productType' => [NodeType::Product->elementType()::find()->typeId($source['id']), NodeType::Product],
            default => [null, null],
        };

        if ($query === null) {
            return [];
        }

        /** @var ElementQueryInterface $query */
        $query->siteId($parent->siteId);
        $rootLevel = 0;

        if ($source['structure']) {
            if ($config['entry'] !== null) {
                $root = Entry::find()->uid($config['entry'])->sectionId($source['id'])->siteId($parent->siteId)->status(null)->one();

                if ($root === null) {
                    return [];
                }

                $query->descendantOf($root)->descendantDist($config['depth']);
                $rootLevel = (int)$root->level;
            } elseif ($config['depth'] !== null) {
                $query->level('<= ' . $config['depth']);
            }

            // Every status, in structure order, so an item that isn't live can be left out with
            // its descendants (a status filter would leave them looking like children of the item
            // before it).
            $elements = $query->status(null)->limit(self::MAX_NODES)->all();
        } else {
            // A flat source only needs its live items.
            $elements = $query->limit($config['limit'] !== null ? min($config['limit'], self::MAX_NODES) : self::MAX_NODES)->all();
        }

        $roots = [];
        $stack = [];
        $skipBelow = null;

        foreach ($elements as $element) {
            $level = $source['structure'] ? (int)$element->level - $rootLevel : 1;

            if ($skipBelow !== null && $level > $skipBelow) {
                continue;
            }

            $skipBelow = null;

            if (!self::_isLive($element)) {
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

            $item = ['node' => $this->_nodeFor($parent, $element, $nodeType, $baseLevel + $level), 'children' => []];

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
        $this->_setRelations($parent, $roots);

        return $roots;
    }

    private static function _isLive(ElementInterface $element): bool
    {
        $status = $element->getStatus();

        return $status === Element::STATUS_ENABLED || $status === Entry::STATUS_LIVE;
    }

    private function _nodeFor(Node $parent, ElementInterface $element, NodeType $nodeType, int $level): Node
    {
        $node = new Node();
        $node->isGenerated = true;
        $node->menuId = $parent->menuId;
        $node->siteId = $parent->siteId;
        $node->structureId = $parent->structureId;
        $node->title = (string)$element->title;
        $node->nodeType = $nodeType->value;
        $node->linkedElementId = $element->id;
        $node->setLinkedElement($element);
        $node->level = $level;
        $node->enabled = true;

        return $node;
    }

    private function _setRelations(Node $parent, array $items): void
    {
        foreach ($items as $item) {
            $item['node']->setEagerLoadedElements('parent', [$parent], new EagerLoadPlan(['handle' => 'parent', 'alias' => 'parent']));
            $this->_setChildren($item['node'], $item['children']);
            $this->_setRelations($item['node'], $item['children']);
        }
    }

    private function _setChildren(Node $node, ?array $children): void
    {
        $children ??= [];
        $node->setEagerLoadedElements('children', array_map(fn(array $item) => $item['node'], $children), new EagerLoadPlan(['handle' => 'children', 'alias' => 'children']));
        $node->setEagerLoadedElements('descendants', $this->_flatten($children), new EagerLoadPlan(['handle' => 'descendants', 'alias' => 'descendants']));
    }

    private function _flatten(array $items): array
    {
        $nodes = [];

        foreach ($items as $item) {
            $nodes[] = $item['node'];

            if (!empty($item['children'])) {
                array_push($nodes, ...$this->_flatten($item['children']));
            }
        }

        return $nodes;
    }
}
