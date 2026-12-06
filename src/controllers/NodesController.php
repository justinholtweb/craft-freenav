<?php

namespace justinholt\freenav\controllers;

use Craft;
use craft\errors\UnsupportedSiteException;
use craft\helpers\Cp;
use craft\helpers\Json;
use craft\models\FieldLayout;
use craft\web\Controller;
use justinholt\freenav\elements\Node;
use justinholt\freenav\enums\NodeType;
use justinholt\freenav\fieldlayoutelements\CraftIconField;
use justinholt\freenav\fieldlayoutelements\CustomAttributesField;
use justinholt\freenav\fieldlayoutelements\GeneratorField;
use justinholt\freenav\fieldlayoutelements\VisibilityRulesField;
use justinholt\freenav\FreeNav;
use justinholt\freenav\models\Menu;
use justinholt\freenav\services\GeneratedNodes;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class NodesController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-free-nav');

        return true;
    }

    public function actionAdd(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $menuId = $request->getRequiredBodyParam('menuId');

        $menu = FreeNav::getInstance()->getMenus()->getMenuById($menuId);

        if (!$menu) {
            throw new NotFoundHttpException('Menu not found');
        }

        $this->_requireEditNodes($menu);

        // Check max nodes
        if ($menu->maxNodes) {
            $currentCount = FreeNav::getInstance()->getNodes()->findNodesInMenu($menuId)->count();
            if ($currentCount >= $menu->maxNodes) {
                return $this->asFailure(Craft::t('free-nav', 'Maximum number of nodes ({max}) reached.', [
                    'max' => $menu->maxNodes,
                ]));
            }
        }

        $nodeData = $request->getBodyParam('node', []);
        if (!is_array($nodeData)) {
            $nodeData = Json::decodeIfJson($nodeData) ?: [];
        }

        // The element picker only offers what the editor can see, but the request can name any id.
        // Without this check an editor could link — and copy the title of — an entry, asset or
        // product they have no access to.
        if (!empty($nodeData['linkedElementId'])) {
            $nodeTypeEnum = NodeType::tryFrom((string)($nodeData['nodeType'] ?? ''));
            $elementType = $nodeTypeEnum?->elementType();
            $element = $elementType ? Craft::$app->getElements()->getElementById(
                (int)$nodeData['linkedElementId'],
                $elementType,
                isset($nodeData['siteId']) ? (int)$nodeData['siteId'] : null,
            ) : null;

            if (!$element || !$element->canView(Craft::$app->getUser()->getIdentity())) {
                return $this->asFailure(Craft::t('free-nav', 'That element doesn’t exist, or you don’t have permission to link to it.'));
            }
        }

        try {
            $nodes = FreeNav::getInstance()->getNodes()->addNodes($menu, [$nodeData]);
        } catch (UnsupportedSiteException $e) {
            $site = Craft::$app->getSites()->getSiteById($e->siteId);

            return $this->asFailure(Craft::t('free-nav', '“{menu}” isn\'t enabled for the {site} site. Enable it in the menu\'s settings, or switch sites.', [
                'menu' => $menu->name,
                'site' => $site->name ?? $e->siteId,
            ]));
        }

        if (empty($nodes)) {
            return $this->asFailure(Craft::t('free-nav', 'Couldn\'t add node.'));
        }

        $node = $nodes[0];

        return $this->asJson([
            'success' => true,
            'node' => [
                'id' => $node->id,
                'title' => $node->title,
                'url' => $node->getUrl(),
                'nodeType' => $node->nodeType,
                'enabled' => $node->enabled,
                'level' => $node->level,
            ],
        ]);
    }

    /**
     * Renders the element-selection input for a linkable node type so the
     * builder UI can inject a working entry/category/asset/product picker.
     */
    public function actionElementSelectHtml(): Response
    {
        $this->requireAcceptsJson();
        $this->_requireEditNodesSomewhere();

        $request = Craft::$app->getRequest();
        $nodeType = (string)$request->getRequiredParam('nodeType');
        $siteId = $request->getParam('siteId');
        $selectedId = $request->getParam('selectedId');

        $linkable = FreeNav::getInstance()->getNodeTypes()->getLinkableElementTypes();
        if (!isset($linkable[$nodeType])) {
            throw new BadRequestHttpException("“{$nodeType}” is not a linkable node type.");
        }

        /** @var class-string<\craft\base\ElementInterface> $elementType */
        $elementType = $linkable[$nodeType]['elementType'];

        $criteria = [];
        if ($siteId) {
            $criteria['siteId'] = (int)$siteId;
        }

        $elements = [];
        if ($selectedId) {
            $element = Craft::$app->getElements()->getElementById(
                (int)$selectedId,
                $elementType,
                $siteId ? (int)$siteId : null,
            );
            // Only show the chip for something the editor may see; the id comes from the request.
            if ($element && $element->canView(Craft::$app->getUser()->getIdentity())) {
                $elements[] = $element;
            }
        }

        $view = $this->getView();

        $html = Cp::elementSelectHtml([
            'id' => 'freenav-linked-element',
            'name' => 'linkedElement',
            'elementType' => $elementType,
            'single' => true,
            'criteria' => $criteria,
            'elements' => $elements,
            'selectionLabel' => Craft::t('free-nav', 'Choose an element'),
        ]);

        return $this->asJson([
            'html' => $html,
            'headHtml' => $view->getHeadHtml(),
            'bodyHtml' => $view->getBodyHtml(),
        ]);
    }

    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $nodeId = $request->getRequiredBodyParam('nodeId');

        $node = $this->_getNode($nodeId);

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        $this->_requireEditNodes($node->getMenu());

        $node->title = $request->getBodyParam('title', $node->title);
        $node->customUrl = $this->_optionalString('customUrl', $node->customUrl);
        $node->classes = $this->_optionalString('classes', $node->classes);
        $node->urlSuffix = $this->_optionalString('urlSuffix', $node->urlSuffix);
        $node->newWindow = (bool)$request->getBodyParam('newWindow', $node->newWindow);
        $node->icon = $this->_optionalString('icon', $node->icon);
        $node->craftIcon = $this->_optionalString('craftIcon', $node->craftIcon);
        $node->badge = $this->_optionalString('badge', $node->badge);

        $customAttributes = $request->getBodyParam('customAttributes');
        if ($customAttributes !== null) {
            $node->customAttributes = Node::normalizeCustomAttributes($customAttributes);
        }

        $visibilityRules = $request->getBodyParam('visibilityRules');
        if ($visibilityRules !== null) {
            $node->setVisibilityRulesFromPost($visibilityRules);
        }

        // The panel posts the Generated Children fields; an API client may send the stored JSON.
        $generator = $request->getBodyParam('generator');
        if (is_array($generator)) {
            $node->generator = GeneratedNodes::configFromPost($generator);
        } elseif (is_string($generator)) {
            $node->generator = $generator === '' ? null : GeneratedNodes::normalizeConfig(Json::decodeIfJson($generator));
        }

        if (!Craft::$app->getElements()->saveElement($node)) {
            $errors = $node->getFirstErrors();

            return $this->asFailure(
                $errors ? implode(' ', $errors) : Craft::t('free-nav', 'Couldn\'t save node.'),
                ['errors' => $node->getErrors()],
            );
        }

        return $this->asJson([
            'success' => true,
            'node' => [
                'id' => $node->id,
                'title' => $node->title,
                'url' => $node->getUrl(),
                'nodeType' => $node->nodeType,
            ],
        ]);
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $nodeId = Craft::$app->getRequest()->getRequiredBodyParam('nodeId');

        $node = $this->_getNode($nodeId);

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        if (!FreeNav::getInstance()->getMenus()->canDeleteNodes(Craft::$app->getUser()->getIdentity(), $node->getMenu())) {
            throw new ForbiddenHttpException('User not authorized to delete nodes in this menu.');
        }

        Craft::$app->getElements()->deleteElement($node);

        return $this->asSuccess(Craft::t('free-nav', 'Node deleted.'));
    }

    public function actionGetNode(): Response
    {
        $this->requireAcceptsJson();

        $nodeId = Craft::$app->getRequest()->getRequiredParam('nodeId');

        $node = $this->_getNode($nodeId);

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        $this->_requireEditNodes($node->getMenu());

        return $this->asJson([
            'id' => $node->id,
            'title' => $node->title,
            'nodeType' => $node->nodeType,
            'customUrl' => $node->customUrl,
            'url' => $node->getUrl(),
            'classes' => $node->classes,
            'urlSuffix' => $node->urlSuffix,
            'newWindow' => $node->newWindow,
            'icon' => $node->icon,
            'badge' => $node->badge,
            'parentId' => $node->getParentId(),
        ]);
    }

    /**
     * The edit panel's Craft-rendered fields: icon picker, custom attributes table and the
     * visibility condition builder, with the scripts they need.
     */
    public function actionEditFields(): Response
    {
        $this->requireAcceptsJson();

        $node = $this->_getNode(Craft::$app->getRequest()->getRequiredParam('nodeId'));

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        $this->_requireEditNodes($node->getMenu());

        $view = $this->getView();
        $layout = $node->getFieldLayout() ?? new FieldLayout(['type' => Node::class]);
        $html = '';

        foreach ([new CraftIconField(), new CustomAttributesField(), new VisibilityRulesField(), new GeneratorField()] as $field) {
            $field->setLayout($layout);
            $html .= $field->formHtml($node);
        }

        return $this->asJson([
            'html' => $html,
            'headHtml' => $view->getHeadHtml(),
            'bodyHtml' => $view->getBodyHtml(),
        ]);
    }

    public function actionGetParentOptions(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $menuId = Craft::$app->getRequest()->getRequiredBodyParam('menuId');
        $excludeNodeId = Craft::$app->getRequest()->getBodyParam('excludeNodeId');

        $menu = FreeNav::getInstance()->getMenus()->getMenuById($menuId);

        if (!$menu) {
            throw new NotFoundHttpException('Menu not found');
        }

        $this->_requireEditNodes($menu);

        $exclude = null;
        if ($excludeNodeId) {
            $exclude = $this->_getNode($excludeNodeId);
        }

        $options = FreeNav::getInstance()->getNodes()->getParentOptions($menu, $exclude, $this->_requestedSiteId());

        return $this->asJson(['options' => $options]);
    }

    public function actionToggleVisibility(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $nodeId = Craft::$app->getRequest()->getRequiredBodyParam('nodeId');
        $enabled = (bool)Craft::$app->getRequest()->getRequiredBodyParam('enabled');

        $node = $this->_getNode($nodeId);

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        $this->_requireEditNodes($node->getMenu());

        $node->enabled = $enabled;
        Craft::$app->getElements()->saveElement($node, false);

        return $this->asSuccess();
    }

    public function actionMoveNode(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $nodeId = $request->getRequiredBodyParam('nodeId');
        $parentId = $request->getBodyParam('parentId');
        $prevId = $request->getBodyParam('prevId');

        $node = $this->_getNode($nodeId);

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        $menu = $node->getMenu();
        $this->_requireEditNodes($menu);
        $nodes = FreeNav::getInstance()->getNodes();

        $parent = $nodes->findNodeInMenu($menu, $parentId, $node->siteId);
        $prevSibling = $nodes->findNodeInMenu($menu, $prevId, $node->siteId);

        if (!$nodes->moveNode($menu, $node, $parent, $prevSibling)) {
            return $this->asFailure(Craft::t('free-nav', 'Couldn\'t move node.'));
        }

        return $this->asSuccess();
    }

    /**
     * A posted text value, with an empty string meaning "none". Absent keeps the current value.
     */
    private function _optionalString(string $name, ?string $current): ?string
    {
        $params = Craft::$app->getRequest()->getBodyParams();

        if (!array_key_exists($name, $params)) {
            return $current;
        }

        if (!is_scalar($params[$name])) {
            return $params[$name] === null ? null : $current;
        }

        $value = trim((string)$params[$name]);

        return $value === '' ? null : $value;
    }

    private function _requireEditNodes(Menu $menu): void
    {
        if (!FreeNav::getInstance()->getMenus()->canEditNodes(Craft::$app->getUser()->getIdentity(), $menu)) {
            throw new ForbiddenHttpException('User not authorized to edit nodes in this menu.');
        }
    }

    /** For the element picker, which is not tied to one menu. */
    private function _requireEditNodesSomewhere(): void
    {
        $user = Craft::$app->getUser()->getIdentity();
        $menus = FreeNav::getInstance()->getMenus();

        foreach ($menus->getAllMenus() as $menu) {
            if ($menus->canEditNodes($user, $menu)) {
                return;
            }
        }

        throw new ForbiddenHttpException('User not authorized to edit nodes.');
    }

    /**
     * A node only has rows for the sites its menu propagates to, so look it up across
     * all sites rather than against whichever site the CP happens to be on.
     */
    private function _getNode(mixed $nodeId): ?Node
    {
        return Node::find()
            ->id($nodeId)
            ->siteId('*')
            ->unique()
            ->preferSites([$this->_requestedSiteId()])
            ->status(null)
            ->one();
    }

    /**
     * The site the builder is working in. Craft doesn't apply ?site= to the current
     * site on CP requests, so this has to go through Cp::requestedSite().
     */
    private function _requestedSiteId(): int
    {
        return Cp::requestedSite()?->id ?? Craft::$app->getSites()->getCurrentSite()->id;
    }
}
