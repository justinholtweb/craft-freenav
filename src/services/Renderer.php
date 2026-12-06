<?php

namespace justinholt\freenav\services;

use Craft;
use craft\helpers\Template;
use DateTime;
use justinholt\freenav\elements\Node;
use justinholt\freenav\enums\Preset;
use justinholt\freenav\FreeNav;
use justinholt\freenav\helpers\NodeHelper;
use Twig\Markup;
use yii\base\Component;

class Renderer extends Component
{
    public function render(string $handle, array $options = []): Markup
    {
        $settings = FreeNav::getInstance()->getSettings();

        // Merge defaults
        $options = array_merge([
            'preset' => $settings->defaultPreset,
            'id' => null,
            'class' => null,
            'ulClass' => null,
            'liClass' => null,
            'aClass' => null,
            'activeClass' => $settings->activeClass,
            'hasChildrenClass' => $settings->hasChildrenClass,
            'maxLevel' => null,
            'overrideTemplate' => null,
            'cache' => $settings->cacheEnabled,
            'cacheDuration' => $settings->cacheDuration,
            'aria' => $settings->ariaEnabled,
            'visibilityCheck' => true,
        ], $options);

        // A query string would make every cache key unique — `?x=1`, `?x=2`… is an easy way to
        // fill the cache — and those pages are rarely the ones worth caching, so render them fresh.
        $request = Craft::$app->getRequest();

        if (!$request->getIsConsoleRequest() && $request->getQueryStringWithoutPath() !== '') {
            $options['cache'] = false;
        }

        // Check cache
        if ($options['cache']) {
            $siteId = (string)Craft::$app->getSites()->getCurrentSite()->id;
            $cacheKey = $this->_cacheKey($options);
            $cached = FreeNav::getInstance()->getMenuCache()->get($handle, $siteId, $cacheKey);

            if ($cached !== null) {
                return Template::raw($cached);
            }
        }

        // Get preset
        $preset = Preset::tryFrom($options['preset'] ?? 'default') ?? Preset::Default;

        // Build the HTML, collecting the cache tags of every element it reads (linked elements and
        // the items generated children list), the way Craft's `{% cache %}` tag does.
        $elementsService = Craft::$app->getElements();
        $elementDependency = null;
        $collectedDuration = null;

        if ($options['cache']) {
            $elementsService->startCollectingCacheInfo();
        }

        try {
            [$html, $changesAt] = $this->_renderMenu($handle, $preset, $options);
        } finally {
            if ($options['cache']) {
                [$elementDependency, $collectedDuration] = $elementsService->stopCollectingCacheInfo();
            }
        }

        // Store in cache, but not past the moment a linked entry goes live or expires: nothing
        // is saved then, so nothing would clear it.
        if ($options['cache']) {
            $duration = (int)$options['cacheDuration'];

            if ($changesAt !== null) {
                $untilChange = max(1, $changesAt->getTimestamp() - time());
                $duration = $duration > 0 ? min($duration, $untilChange) : $untilChange;
            }

            if (is_int($collectedDuration) && $collectedDuration > 0) {
                $duration = $duration > 0 ? min($duration, $collectedDuration) : $collectedDuration;
            }

            $siteId = (string)Craft::$app->getSites()->getCurrentSite()->id;
            $cacheKey = $this->_cacheKey($options);
            FreeNav::getInstance()->getMenuCache()->set(
                $handle,
                $siteId,
                $cacheKey,
                $html,
                $duration,
                $elementDependency,
            );
        }

        return Template::raw($html);
    }

    /**
     * What the rendered HTML depends on, beyond the options: the page (active and current
     * classes, URL-segment rules) and who is looking (logged-in and user-group rules).
     *
     * Until 5.1.5 the key was the options alone, so the first visitor's render was served to
     * everyone — a menu rendered for a logged-in admin, members-only links included, went to
     * anonymous visitors, and the active item was whatever page warmed the cache.
     */
    private function _cacheKey(array $options): string
    {
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser()->getIdentity();

        $context = [
            'options' => $options,
            'url' => $request->getIsConsoleRequest() ? '' : $request->getHostInfo() . '/' . $request->getFullPath(),
            'user' => $user ? ['in' => true, 'groups' => array_map(fn($group) => $group->id, $user->getGroups())] : ['in' => false],
        ];

        if ($user) {
            sort($context['user']['groups']);
        }

        return md5(json_encode($context));
    }

    public function renderPreset(string $handle, Preset $preset, array $options = []): Markup
    {
        $options['preset'] = $preset->value;
        return $this->render($handle, $options);
    }

    public function tree(string $handle, array $criteria = []): array
    {
        $query = Node::find()
            ->menuHandle($handle)
            ->status('enabled');

        foreach ($criteria as $key => $value) {
            if (method_exists($query, $key)) {
                $query->$key($value);
            } else {
                $query->$key = $value;
            }
        }

        // Generated children follow their node unless the criteria pick out part of the menu.
        $nodes = array_intersect_key($criteria, array_flip(['level', 'limit', 'offset', 'id', 'descendantOf', 'ancestorOf'])) === []
            ? FreeNav::getInstance()->getGeneratedNodes()->expand($query->all())
            : $query->all();

        return NodeHelper::buildTree($nodes);
    }

    public function getActiveNode(string $handle): ?Node
    {
        $nodes = FreeNav::getInstance()->getGeneratedNodes()->expand(Node::find()
            ->menuHandle($handle)
            ->status('enabled')
            ->all());

        foreach ($nodes as $node) {
            if ($node->isCurrent()) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: ?DateTime} the HTML, and when a linked element next changes status on its own
     */
    private function _renderMenu(string $handle, Preset $preset, array $options): array
    {
        // Custom template override
        if (!empty($options['overrideTemplate'])) {
            $templatePath = $options['overrideTemplate'];
        } else {
            $templatePath = 'free-nav/_presets/' . $preset->templateName();
        }

        // Get nodes
        $query = Node::find()
            ->menuHandle($handle)
            ->status('enabled');

        if ($options['maxLevel'] ?? null) {
            $query->level('<= ' . $options['maxLevel']);
        }

        $nodes = FreeNav::getInstance()->getGeneratedNodes()->expand($query->all(), ($options['maxLevel'] ?? null) ? (int)$options['maxLevel'] : null);
        $changesAt = null;

        foreach ($nodes as $node) {
            $date = $node->getLinkedElementStatusChangeDate();

            if ($date !== null && ($changesAt === null || $date < $changesAt)) {
                $changesAt = $date;
            }
        }

        // Without the visibility check, rules are skipped, but a node whose linked element isn't
        // live is still dropped: it would be a link to a 404.
        $nodes = array_filter($nodes, fn(Node $node) => $options['visibilityCheck'] ? $node->isVisible() : $node->isLinkedElementLive());

        // Presets nest by level, so drop the descendants of any node that was
        // filtered out instead of letting them surface as their own top-level items
        $nodes = NodeHelper::flattenTree(NodeHelper::buildTree(array_values($nodes)));

        if (empty($nodes)) {
            return ['', $changesAt];
        }

        $menu = FreeNav::getInstance()->getMenus()->getMenuByHandle($handle);

        // Render template
        $view = Craft::$app->getView();
        $oldTemplateMode = $view->getTemplateMode();

        // If using built-in preset, use CP template mode to find it in plugin templates
        if (empty($options['overrideTemplate'])) {
            $view->setTemplateMode($view::TEMPLATE_MODE_CP);
        }

        try {
            $html = $view->renderTemplate($templatePath, [
                'nodes' => $nodes,
                'menu' => $menu,
                'options' => $options,
            ]);
        } finally {
            $view->setTemplateMode($oldTemplateMode);
        }

        return [$html, $changesAt];
    }
}
