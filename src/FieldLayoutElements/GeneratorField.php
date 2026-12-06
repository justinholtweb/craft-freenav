<?php

declare(strict_types=1);

namespace JustinHoltWeb\FreeNav\FieldLayoutElements;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseNativeField;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Contracts\Node as UiNode;
use CraftCms\Cms\Ui\Controls\Combobox;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Nodes\Group;
use JustinHoltWeb\FreeNav\Elements\Node;
use JustinHoltWeb\FreeNav\Services\GeneratedNodes;
use Override;

use function CraftCms\Cms\t;

/**
 * The node's generated children: a section to list, optionally the entry to start under, depth,
 * limit and where they go. Posted as `generator[…]`; {@see GeneratedNodes::configFromRequest()}.
 */
class GeneratorField extends BaseNativeField
{
    public string $attribute = 'generator';

    public bool $requirable = false;

    #[Override]
    protected function defaultLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        return t('Generated Children', category: 'free-nav');
    }

    #[Override]
    protected function defaultInstructions(?ElementInterface $element = null, bool $static = false): ?string
    {
        return t('List a section’s entries under this node, kept up to date as entries are added, moved, disabled or deleted. They aren’t stored as nodes, and they come after (or before) the children added here.', category: 'free-nav');
    }

    #[Override]
    protected function uiControl(FieldLayoutElementContext $context): ?Control
    {
        // Several controls, built in uiNode().
        return null;
    }

    #[Override]
    public function uiNode(FieldLayoutElementContext $context): ?UiNode
    {
        $node = $context->element instanceof Node ? $context->element : null;
        $config = $node?->getGeneratorConfig();
        $mode = $context->mode === ControlMode::Editable ? ControlMode::Editable : ControlMode::ReadOnly;
        $entry = $config['entry'] ?? null ? Entry::find()->uid($config['entry'])->status(null)->site('*')->unique()->one() : null;

        return Group::make('freenav-generator-'.($this->uid ?? 'field'), [
            UiField::make(t('Section', category: 'free-nav'), Combobox::make([$this->attribute, 'source'])
                ->options([['label' => t('None', category: 'free-nav'), 'value' => ''], ...GeneratedNodes::sourceOptions()])
                ->value($config['source'] ?? '')
                ->mode($mode)),
            UiField::make(t('Under Entry', category: 'free-nav'), ElementSelect::make([$this->attribute, 'entry'])
                ->elementType(Entry::class)
                ->selectionLabel(t('Choose', category: 'free-nav'))
                ->limit(1)
                ->value($entry !== null ? [$entry->id] : [])
                ->mode($mode))
                ->instructions(t('Structure sections only: list the descendants of this entry instead of the whole section.', category: 'free-nav')),
            UiField::make(t('Levels', category: 'free-nav'), Number::make([$this->attribute, 'depth'])->min(1)->size(3)->value($config['depth'] ?? null)->mode($mode))
                ->instructions(t('How many levels deep to go. Blank for all.', category: 'free-nav')),
            UiField::make(t('Limit', category: 'free-nav'), Number::make([$this->attribute, 'limit'])->min(1)->size(3)->value($config['limit'] ?? null)->mode($mode))
                ->instructions(t('The most entries under each item. Blank for no limit.', category: 'free-nav')),
            UiField::make(t('Position', category: 'free-nav'), Combobox::make([$this->attribute, 'position'])
                ->options([
                    ['label' => t('After', category: 'free-nav'), 'value' => GeneratedNodes::POSITION_AFTER],
                    ['label' => t('Before', category: 'free-nav'), 'value' => GeneratedNodes::POSITION_BEFORE],
                ])
                ->value($config['position'] ?? GeneratedNodes::POSITION_AFTER)
                ->mode($mode))
                ->instructions(t('Whether they come after or before the children added here.', category: 'free-nav')),
        ])
            ->asField()
            ->label($this->label())
            ->instructions($this->instructionsText($context->element, $mode !== ControlMode::Editable))
            ->layoutUid($this->uid);
    }
}
