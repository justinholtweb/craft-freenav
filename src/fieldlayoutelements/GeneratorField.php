<?php

namespace justinholt\freenav\fieldlayoutelements;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\fieldlayoutelements\BaseNativeField;
use craft\helpers\Cp;
use justinholt\freenav\elements\Node;
use justinholt\freenav\services\GeneratedNodes;

/**
 * The node's generated children: a section, category group or product type to list, optionally
 * the entry to start under, depth, limit and where they go. Posted as `generator[…]`;
 * {@see GeneratedNodes::configFromPost()}.
 */
class GeneratorField extends BaseNativeField
{
    public string $attribute = 'generator';
    public bool $requirable = false;

    public function defaultLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        return Craft::t('free-nav', 'Generated Children');
    }

    public function instructions(?ElementInterface $element = null, bool $static = false): ?string
    {
        return Craft::t('free-nav', 'List a section’s entries, a category group or a product type under this node, kept up to date as items are added, moved, disabled or deleted. They aren’t stored as nodes.');
    }

    protected function inputHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        /** @var Node|null $element */
        $config = $element?->getGeneratorConfig();
        $entry = ($config['entry'] ?? null) ? Entry::find()->uid($config['entry'])->status(null)->site('*')->unique()->one() : null;

        return Cp::selectFieldHtml([
            'label' => Craft::t('free-nav', 'Source'),
            'id' => 'generator-source',
            'name' => 'generator[source]',
            'options' => GeneratedNodes::sourceOptions(),
            'value' => $config['source'] ?? '',
            'disabled' => $static,
        ]) . Cp::elementSelectFieldHtml([
            'label' => Craft::t('free-nav', 'Under Entry'),
            'instructions' => Craft::t('free-nav', 'Structure sections only: list the descendants of this entry instead of the whole section.'),
            'id' => 'generator-entry',
            'name' => 'generator[entry]',
            'elementType' => Entry::class,
            'elements' => $entry ? [$entry] : [],
            'limit' => 1,
            'disabled' => $static,
        ]) . Cp::textFieldHtml([
            'label' => Craft::t('free-nav', 'Levels'),
            'instructions' => Craft::t('free-nav', 'How many levels deep to go. Blank for all.'),
            'id' => 'generator-depth',
            'name' => 'generator[depth]',
            'type' => 'number',
            'min' => 1,
            'size' => 4,
            'value' => $config['depth'] ?? '',
            'disabled' => $static,
        ]) . Cp::textFieldHtml([
            'label' => Craft::t('free-nav', 'Limit'),
            'instructions' => Craft::t('free-nav', 'The most items under each item. Blank for no limit.'),
            'id' => 'generator-limit',
            'name' => 'generator[limit]',
            'type' => 'number',
            'min' => 1,
            'size' => 4,
            'value' => $config['limit'] ?? '',
            'disabled' => $static,
        ]) . Cp::selectFieldHtml([
            'label' => Craft::t('free-nav', 'Position'),
            'instructions' => Craft::t('free-nav', 'Whether they come after or before the children added here.'),
            'id' => 'generator-position',
            'name' => 'generator[position]',
            'options' => [
                ['label' => Craft::t('free-nav', 'After'), 'value' => GeneratedNodes::POSITION_AFTER],
                ['label' => Craft::t('free-nav', 'Before'), 'value' => GeneratedNodes::POSITION_BEFORE],
            ],
            'value' => $config['position'] ?? GeneratedNodes::POSITION_AFTER,
            'disabled' => $static,
        ]);
    }
}
