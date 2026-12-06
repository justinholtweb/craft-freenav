<?php

declare(strict_types=1);

namespace JustinHoltWeb\FreeNav\Elements\Conditions;

use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Conditions\HasDescendantsRule;
use CraftCms\Cms\Element\Conditions\LevelConditionRule;
use Override;

/**
 * The Node Fields layout's conditions. Level and Has Descendants are Craft's own structure rules
 * (Entries offer them too), so a field can show on top-level nodes only, or on nodes with children.
 */
class NodeCondition extends ElementCondition
{
    #[Override]
    protected function selectableConditionRules(): array
    {
        return array_merge(parent::selectableConditionRules(), [
            NodeTypeConditionRule::class,
            LevelConditionRule::class,
            HasDescendantsRule::class,
        ]);
    }
}
