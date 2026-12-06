<?php
/**
 * Generated children (a node that lists a section, category group or product type), the edit
 * panel's Generated Children fields, the mega preset's description option, and a disabled node's
 * children staying out of the tree.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-freenav/tests/integration/generated.php
 *
 * Idempotent and self-cleaning: the menu, entries, categories, section, group, entry type and user
 * it makes are removed at the end. Commerce products are only read (the first product type).
 */

$root = getcwd();
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fieldlayoutelements\TitleField;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use justinholt\freenav\elements\Node;
use justinholt\freenav\FreeNav;
use justinholt\freenav\models\Menu;
use justinholt\freenav\models\MenuSiteSettings;

Craft::$app->getPlugins()->loadPlugins();

$passed = 0;
$failed = 0;

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();
    } catch (Throwable $e) {
        $result = get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
    }

    if ($result === true) {
        $passed++;
        echo "  ✓ $label\n";
    } else {
        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : var_export($result, true)) . "\n";
    }
}

function outline(array $nodes): array
{
    return array_map(fn(Node $node) => str_repeat('-', (int)$node->level - 1) . $node->title . ($node->isGenerated ? '*' : ''), $nodes);
}

$plugin = FreeNav::getInstance();
$elements = Craft::$app->getElements();
$primary = Craft::$app->getSites()->getPrimarySite();
$run = substr(bin2hex(random_bytes(3)), 0, 6);
$made = ['sections' => [], 'entryTypes' => [], 'groups' => [], 'users' => [], 'menus' => []];

try {
    // A structure section: Tools > Saws, Drills; Garden > Hoses; Paint
    $type = new EntryType(['name' => "FN Page $run", 'handle' => "fnPage$run"]);
    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [new EntryTitleField()]])]);
    $type->setFieldLayout($layout);
    Craft::$app->getEntries()->saveEntryType($type) or throw new RuntimeException('entry type: ' . json_encode($type->getErrors()));
    $made['entryTypes'][] = $type->id;

    $section = new Section([
        'name' => "FN Products $run",
        'handle' => "fnProducts$run",
        'type' => Section::TYPE_STRUCTURE,
        'siteSettings' => [new Section_SiteSettings(['siteId' => $primary->id, 'enabledByDefault' => true, 'hasUrls' => true, 'uriFormat' => "fn-$run/{slug}", 'template' => 'index'])],
    ]);
    $section->setEntryTypes([$type]);
    Craft::$app->getEntries()->saveSection($section) or throw new RuntimeException('section: ' . json_encode($section->getErrors()));
    $made['sections'][] = $section->id;

    $entry = function(string $title, ?Entry $parent = null) use ($section, $type, $primary, $elements): Entry {
        $entry = new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'siteId' => $primary->id, 'title' => $title]);
        if ($parent) {
            $entry->setParentId($parent->id);
        }
        $elements->saveElement($entry) or throw new RuntimeException("entry $title: " . json_encode($entry->getErrors()));
        return $entry;
    };

    $tools = $entry('Tools');
    $entry('Saws', $tools);
    $entry('Drills', $tools);
    $garden = $entry('Garden');
    $entry('Hoses', $garden);
    $entry('Paint');

    // A category group: Indoor > Lamps; Outdoor
    $group = new CategoryGroup(['name' => "FN Cats $run", 'handle' => "fnCats$run"]);
    $group->setSiteSettings(array_map(fn($site) => new CategoryGroup_SiteSettings(['siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => "fn-cat-$run/{slug}", 'template' => 'index']), array_column(Craft::$app->getSites()->getAllSites(), null, 'id')));
    $catLayout = new FieldLayout(['type' => Category::class]);
    $catLayout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $catLayout, 'elements' => [new TitleField()]])]);
    $group->setFieldLayout($catLayout);
    Craft::$app->getCategories()->saveGroup($group) or throw new RuntimeException('group: ' . json_encode($group->getErrors()));
    $made['groups'][] = $group->id;
    $indoor = new Category(['groupId' => $group->id, 'title' => 'Indoor']);
    $elements->saveElement($indoor) or throw new RuntimeException('category');
    $lamps = new Category(['groupId' => $group->id, 'title' => 'Lamps']);
    $lamps->setParentId($indoor->id);
    $elements->saveElement($lamps) or throw new RuntimeException('category');
    $outdoor = new Category(['groupId' => $group->id, 'title' => 'Outdoor']);
    $elements->saveElement($outdoor) or throw new RuntimeException('category');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();

    $menu = new Menu(['name' => "Generated $run", 'handle' => "generated$run"]);
    $menu->setSiteSettings(array_map(fn($site) => new MenuSiteSettings(['siteId' => $site->id, 'enabled' => true]), array_column(Craft::$app->getSites()->getAllSites(), null, 'id')));
    $plugin->getMenus()->saveMenu($menu) or throw new RuntimeException('menu: ' . json_encode($menu->getErrors()));
    $made['menus'][] = $menu->id;
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    $menu = $plugin->getMenus()->getMenuById($menu->id);

    $node = function(string $title, array $attributes = [], ?Node $parent = null) use ($plugin, $menu): Node {
        [$node] = $plugin->getNodes()->addNodes($menu, [['title' => $title, 'nodeType' => 'passive', 'parentId' => $parent?->id] + $attributes]);
        return $node;
    };
    $expand = fn() => $plugin->getGeneratedNodes()->expand(Node::find()->menuId($menu->id)->all());
    $source = 'section:' . $section->uid;

    echo "Generating children\n";

    $shop = $node('Shop', ['generator' => ['source' => $source]]);
    $node('Sale', [], $shop);

    check('a structure section is listed under its node, after the node’s own children, nested', function() use ($expand, $tools) {
        $nodes = $expand();
        $expected = ['Shop', '-Sale', '-Tools*', '--Saws*', '--Drills*', '-Garden*', '--Hoses*', '-Paint*'];

        if (outline($nodes) !== $expected) {
            return json_encode(outline($nodes));
        }

        return ($nodes[2]->getUrl() === $tools->getUrl() && $nodes[2]->id === null && outline($nodes[0]->getChildren()->all()) === ['-Sale', '-Tools*', '-Garden*', '-Paint*'])
            ?: 'children/url: ' . json_encode(outline($nodes[0]->getChildren()->all()));
    });

    $setGenerator = function(array $config) use ($shop, $elements) {
        $fresh = Node::find()->id($shop->id)->one();
        $fresh->generator = $config;
        $elements->saveElement($fresh) or throw new RuntimeException(json_encode($fresh->getErrors()));
    };

    check('before the node’s own children, to a depth, with a limit per parent', function() use ($expand, $setGenerator, $source) {
        $setGenerator(['source' => $source, 'position' => 'before', 'depth' => 1, 'limit' => 2]);

        return outline($expand()) === ['Shop', '-Tools*', '-Garden*', '-Sale'] ?: json_encode(outline($expand()));
    });

    check('the descendants of one entry', function() use ($expand, $setGenerator, $source, $tools) {
        $setGenerator(['source' => $source, 'entry' => $tools->uid]);

        return outline($expand()) === ['Shop', '-Sale', '-Saws*', '-Drills*'] ?: json_encode(outline($expand()));
    });

    check('a category group, nested', function() use ($expand, $setGenerator, $group) {
        $setGenerator(['source' => 'categoryGroup:' . $group->uid]);
        $nodes = $expand();

        return (outline($nodes) === ['Shop', '-Sale', '-Indoor*', '--Lamps*', '-Outdoor*'] && $nodes[2]->nodeType === 'category' && $nodes[2]->getUrl())
            ?: json_encode(outline($nodes));
    });

    check('a Commerce product type, flat, with a limit', function() use ($expand, $setGenerator) {
        $type = craft\commerce\Plugin::getInstance()->getProductTypes()->getAllProductTypes()[0] ?? null;
        if (!$type) {
            return 'no product type in the harness';
        }
        $setGenerator(['source' => 'productType:' . $type->uid, 'limit' => 3]);
        $nodes = $expand();
        $generated = array_values(array_filter($nodes, fn(Node $n) => $n->isGenerated));

        return (count($generated) === 3 && $generated[0]->nodeType === 'product' && (int)$generated[0]->level === 2)
            ?: json_encode(outline($nodes));
    });

    check('a disabled entry drops out with its descendants, and a new entry appears', function() use ($expand, $setGenerator, $source, $tools, $elements, $entry) {
        $setGenerator(['source' => $source]);
        $fresh = Entry::find()->id($tools->id)->one();
        $fresh->enabled = false;
        $elements->saveElement($fresh);
        $entry('Lighting');

        try {
            $outline = outline($expand());
        } finally {
            $fresh = Entry::find()->id($tools->id)->status(null)->one();
            $fresh->enabled = true;
            $elements->saveElement($fresh);
        }

        return $outline === ['Shop', '-Sale', '-Garden*', '--Hoses*', '-Paint*', '-Lighting*'] ?: json_encode($outline);
    });

    check('every preset renders them; maxLevel cuts them off', function() use ($plugin, $menu) {
        foreach (['default', 'dropdown', 'sidebar', 'footer', 'mega'] as $preset) {
            $html = (string)$plugin->getRenderer()->render($menu->handle, ['preset' => $preset, 'cache' => false]);
            if (!str_contains($html, 'Saws') || !str_contains($html, 'Hoses')) {
                return "$preset: $html";
            }
        }

        $html = (string)$plugin->getRenderer()->render($menu->handle, ['cache' => false, 'maxLevel' => 2]);

        return (str_contains($html, 'Tools') && !str_contains($html, 'Saws')) ?: $html;
    });

    check('tree() and nodes() include them; narrowed queries and withGenerated(false) don’t', function() use ($menu) {
        $variable = new justinholt\freenav\variables\FreeNavVariable();
        $tree = $variable->tree($menu->handle);
        $titles = array_map(fn($item) => $item['node']->title, $tree[0]['children']);

        if ($titles !== ['Sale', 'Tools', 'Garden', 'Paint', 'Lighting']) {
            return 'tree: ' . json_encode($titles);
        }

        return (count($variable->nodes($menu->handle)->all()) === 9
            && count($variable->nodes($menu->handle)->withGenerated(false)->all()) === 2
            && count($variable->nodes($menu->handle)->level(1)->all()) === 1)
            ?: 'nodes: ' . json_encode(outline($variable->nodes($menu->handle)->all()));
    });

    check('the cached menu clears when an entry is added to the section', function() use ($plugin, $menu, $entry) {
        $plugin->getMenuCache()->invalidateAll();
        $render = fn() => (string)$plugin->getRenderer()->render($menu->handle, ['cache' => true]);

        if (str_contains($render(), 'Ladders')) {
            return 'already there';
        }

        $entry('Ladders');

        return str_contains($render(), 'Ladders') ?: 'the cached menu kept the old entries';
    });

    check('a bad source or a stray entry is refused on save; the export carries the generator', function() use ($shop, $elements, $plugin, $menu, $source, $group) {
        $fresh = Node::find()->id($shop->id)->one();
        $fresh->generator = ['source' => 'section:nope'];
        if ($elements->saveElement($fresh) || !str_contains((string)$fresh->getFirstError('generator'), 'Channel or Structure')) {
            return 'bad source: ' . json_encode($fresh->getErrors());
        }

        $stray = Category::find()->groupId($group->id)->one();
        $fresh->generator = ['source' => $source, 'entry' => $stray->uid];
        if ($elements->saveElement($fresh)) {
            return 'stray entry saved';
        }

        $export = $plugin->getMenuTransfer()->exportMenu($menu);

        return (($export['nodes'][0]['generator']['source'] ?? null) === $source && count($export['nodes'][0]['children']) === 1 && $export['freeNav'] === '1.4.0')
            ?: json_encode($export['nodes'][0]);
    });

    echo "\nOver HTTP\n";

    $password = 'fn-' . bin2hex(random_bytes(12));
    $admin = new User(['username' => "freenav-gen-$run", 'email' => "freenav-gen-$run@example.com", 'admin' => true]);
    $admin->newPassword = $password;
    $elements->saveElement($admin, false);
    Craft::$app->getUsers()->activateUser($admin);
    $made['users'][] = $admin->id;

    $http = new Client(['base_uri' => 'http://localhost/', 'cookies' => new CookieJar(), 'http_errors' => false, 'allow_redirects' => false]);
    $csrf = static function() use ($http): string {
        $info = json_decode((string)$http->get('index.php?p=actions/users/session-info', ['headers' => ['Accept' => 'application/json']])->getBody(), true);
        return (string)($info['csrfTokenValue'] ?? '');
    };
    $http->post('index.php?p=actions/users/login', [
        'headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'],
        'form_params' => ['loginName' => $admin->username, 'password' => $password, 'CRAFT_CSRF_TOKEN' => $csrf()],
    ]);

    check('the edit panel shows the Generated Children fields with the saved settings', function() use ($http, $shop, $section, $source) {
        $response = $http->get('index.php?p=admin/actions/free-nav/nodes/edit-fields&nodeId=' . $shop->id, ['headers' => ['Accept' => 'application/json']]);
        $html = json_decode((string)$response->getBody(), true)['html'] ?? '';

        return (str_contains($html, 'Generated Children') && str_contains($html, 'name="generator[source]"') && str_contains($html, "value=\"$source\" selected") && str_contains($html, htmlspecialchars($section->name)))
            ?: $response->getStatusCode() . ' ' . substr(strip_tags($html), 0, 400);
    });

    check('the panel’s save stores the generator, the entry picker’s ID as a UID', function() use ($http, $csrf, $shop, $source, $tools) {
        $response = $http->post('index.php?p=admin/actions/free-nav/nodes/save', [
            'headers' => ['Accept' => 'application/json'],
            'form_params' => [
                'nodeId' => $shop->id,
                'title' => 'Shop',
                'generator' => ['source' => $source, 'entry' => [$tools->id], 'depth' => '1', 'limit' => '', 'position' => 'before'],
                'CRAFT_CSRF_TOKEN' => $csrf(),
            ],
        ]);
        $config = Node::find()->id($shop->id)->one()?->getGeneratorConfig();

        return ($config === ['source' => $source, 'entry' => $tools->uid, 'depth' => 1, 'limit' => null, 'position' => 'before'])
            ?: $response->getStatusCode() . ' ' . $response->getBody() . ' ' . json_encode($config);
    });

    check('the builder tree says what the node lists', function() use ($http, $menu) {
        $html = (string)$http->get("index.php?p=admin/free-nav/menus/{$menu->id}/build")->getBody();

        return str_contains($html, 'Lists the entries under “Tools”') ?: substr(strip_tags($html), 0, 300);
    });

    check('the REST API includes generated children, marked', function() use ($http, $menu, $shop, $source, $elements) {
        $fresh = Node::find()->id($shop->id)->one();
        $fresh->generator = ['source' => $source, 'depth' => 1];
        $elements->saveElement($fresh);
        $data = json_decode((string)$http->get('index.php?p=actions/free-nav/api/get-menu&handle=' . $menu->handle)->getBody(), true);
        $children = $data['nodes'][0]['children'] ?? [];
        $titles = array_map(fn($child) => $child['title'] . ($child['generated'] ? '*' : ''), $children);

        return $titles === ['Sale', 'Tools*', 'Garden*', 'Paint*', 'Lighting*', 'Ladders*'] ?: json_encode($titles);
    });

    echo "\nTree and presets\n";

    check('a disabled node’s children stay out of tree() instead of joining the sibling before it', function() use ($node, $plugin, $menu) {
        $node('A');
        $b = $node('B', ['enabled' => false]);
        $node('B1', [], $b);
        $tree = $plugin->getRenderer()->tree($menu->handle);
        $a = array_values(array_filter($tree, fn($item) => $item['node']->title === 'A'))[0] ?? null;

        return ($a !== null && $a['children'] === []) ?: json_encode(array_map(fn($c) => $c['node']->title, $a['children'] ?? []));
    });
} catch (Throwable $e) {
    $failed++;
    echo 'SETUP: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    foreach ($made['menus'] as $id) {
        if ($menu = $plugin->getMenus()->getMenuById($id)) {
            foreach (Node::find()->menuId($id)->siteId('*')->status(null)->trashed(null)->all() as $n) {
                $elements->deleteElement($n, true);
            }
            $plugin->getMenus()->deleteMenu($menu);
        }
    }
    foreach ($made['sections'] as $id) {
        foreach (Entry::find()->sectionId($id)->siteId('*')->status(null)->trashed(null)->all() as $e) {
            $elements->deleteElement($e, true);
        }
        if ($s = Craft::$app->getEntries()->getSectionById($id)) {
            Craft::$app->getEntries()->deleteSection($s);
        }
    }
    foreach ($made['entryTypes'] as $id) {
        if ($t = Craft::$app->getEntries()->getEntryTypeById($id)) {
            Craft::$app->getEntries()->deleteEntryType($t);
        }
    }
    foreach ($made['groups'] as $id) {
        foreach (Category::find()->groupId($id)->siteId('*')->status(null)->trashed(null)->all() as $c) {
            $elements->deleteElement($c, true);
        }
        if ($g = Craft::$app->getCategories()->getGroupById($id)) {
            Craft::$app->getCategories()->deleteGroup($g);
        }
    }
    foreach ($made['users'] as $id) {
        if ($u = User::find()->id($id)->status(null)->one()) {
            $elements->deleteElement($u, true);
        }
    }
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    Craft::$app->getProjectConfig()->writeYamlFiles(true);
}

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
